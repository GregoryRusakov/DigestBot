<?php

declare(strict_types=1);

namespace DigestBot\Service\Prompt;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Подстановка переменных в промпт и сборка сообщений для GigaChat.
 */
final class PromptRenderer
{
    /**
     * @param array<string, mixed> $bot
     * @param list<array<string, mixed>> $files
     * @return array{
     *     system: string,
     *     user: string,
     *     messages: list<array{role: string, content: string}>,
     *     chars: int
     * }
     */
    public function render(array $bot, array $files, ?int $timestamp = null, ?int $maxChars = null): array
    {
        $timestamp ??= time();
        $timezone = $this->timezone((string) ($bot['timezone'] ?? 'UTC'));
        $moment = (new DateTimeImmutable('@' . $timestamp))->setTimezone($timezone);

        $names = array_map(static fn (array $file): string => (string) $file['name'], $files);

        $blocks = [];
        foreach ($files as $file) {
            $blocks[] = sprintf("=== Файл: %s ===\n%s", $file['name'], rtrim((string) $file['content']));
        }

        $replacements = [
            '{{bot.name}}' => (string) ($bot['name'] ?? ''),
            '{{run.datetime}}' => $moment->format('d.m.Y H:i:s'),
            '{{run.date}}' => $moment->format('d.m.Y'),
            '{{catalog.path}}' => (string) ($bot['catalog_path'] ?? ''),
            '{{files.count}}' => (string) count($files),
            '{{files.list}}' => implode("\n", $names),
            '{{files.content}}' => implode("\n\n", $blocks),
        ];

        $template = (string) ($bot['prompt_template'] ?? '');
        $user = strtr($template, $replacements);

        // Если шаблон пуст, но файлы есть — отправляем хотя бы их, чтобы запрос не был пустым.
        if (trim($user) === '' && $files !== []) {
            $user = implode("\n\n", $blocks);
        }

        $system = trim((string) ($bot['system_prompt'] ?? ''));

        $messages = [];
        if ($system !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }
        $messages[] = ['role' => 'user', 'content' => $user];

        if ($maxChars !== null && $maxChars > 0) {
            $messages = $this->clamp($messages, $maxChars);
        }

        $systemOut = '';
        $userOut = '';

        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $systemOut = $message['content'];
            } else {
                $userOut = $message['content'];
            }
        }

        return [
            'system' => $systemOut,
            'user' => $userOut,
            'messages' => $messages,
            'chars' => mb_strlen($systemOut) + mb_strlen($userOut),
        ];
    }

    /**
     * Обрезает запрос до лимита символов с конца: сначала хвост промпта,
     * системное сообщение страдает последним.
     *
     * @param list<array{role: string, content: string}> $messages
     * @return list<array{role: string, content: string}>
     */
    private function clamp(array $messages, int $maxChars): array
    {
        $total = 0;
        foreach ($messages as $message) {
            $total += mb_strlen($message['content']);
        }

        if ($total <= $maxChars) {
            return $messages;
        }

        $excess = $total - $maxChars;

        for ($index = count($messages) - 1; $index >= 0 && $excess > 0; $index--) {
            $length = mb_strlen($messages[$index]['content']);

            if ($length === 0) {
                continue;
            }

            $cut = min($length, $excess);
            $messages[$index]['content'] = mb_substr($messages[$index]['content'], 0, $length - $cut);
            $excess -= $cut;
        }

        return array_values(array_filter(
            $messages,
            static fn (array $message): bool => trim($message['content']) !== '',
        ));
    }

    private function timezone(string $name): DateTimeZone
    {
        try {
            return new DateTimeZone($name === '' ? 'UTC' : $name);
        } catch (Throwable) {
            return new DateTimeZone('UTC');
        }
    }
}
