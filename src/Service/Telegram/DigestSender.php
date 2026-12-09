<?php

declare(strict_types=1);

namespace DigestBot\Service\Telegram;

use DigestBot\Support\ProjectPath;
use RuntimeException;

/** Находит последний файл ответа и отправляет его через Telegram. */
final class DigestSender
{
    public function __construct(
        private readonly string $projectRoot,
        private readonly TelegramClient $telegram,
    ) {
    }

    public function latest(string $directory): ?string
    {
        if (trim($directory) === '') {
            throw new RuntimeException('Укажите каталог ответов на вкладке «Провайдер ИИ».');
        }

        $path = ProjectPath::resolve($directory, $this->projectRoot);
        if ($path === null || !is_readable($path)) {
            throw new RuntimeException('Каталог ответов недоступен. Проверьте путь и права доступа.');
        }

        $items = @scandir($path);
        if ($items === false) {
            throw new RuntimeException('Не удалось прочитать каталог ответов.');
        }

        $latest = null;
        $latestTime = null;
        foreach ($items as $name) {
            if (str_starts_with($name, '.')) {
                continue;
            }
            $file = $path . DIRECTORY_SEPARATOR . $name;
            if (is_link($file) || !is_file($file)) {
                continue;
            }
            $mtime = filemtime($file);
            if ($mtime === false) {
                throw new RuntimeException('Не удалось определить время изменения файла: ' . $name);
            }
            if ($latest === null || $mtime > $latestTime || ($mtime === $latestTime && strcmp($name, basename($latest)) > 0)) {
                $latest = $file;
                $latestTime = $mtime;
            }
        }

        return $latest;
    }

    public function send(
        string $file,
        string $token,
        string $chatId,
        string $mode,
        string $format,
        ?int $threadId,
        string $before = '',
        string $after = '',
    ): void {
        $content = @file_get_contents($file);
        if ($content === false) {
            throw new RuntimeException('Не удалось прочитать файл дайджеста.');
        }
        $isText = mb_check_encoding($content, 'UTF-8') && !str_contains($content, "\0");
        if (!$isText && (trim($before) !== '' || trim($after) !== '')) {
            throw new RuntimeException('Дополнительный текст можно добавить только к файлу в формате UTF-8.');
        }
        if (trim($before) !== '') {
            $content = rtrim($before, "\r\n") . "\n\n" . $content;
        }
        if (trim($after) !== '') {
            $content = rtrim($content, "\r\n") . "\n\n" . ltrim($after, "\r\n");
        }
        $asDocument = $mode === 'document' || ($mode === 'auto' && (!$isText || mb_strlen($content) > 4096));
        if (!$asDocument && (!$isText || trim($content) === '')) {
            throw new RuntimeException('Файл пуст или не содержит текст UTF-8. Выберите отправку файлом.');
        }

        $this->telegram->sendToChats($chatId, function (string $recipient) use ($token, $file, $content, $threadId, $format, $asDocument): void {
            if ($asDocument) {
                $this->telegram->sendDocument($token, $recipient, basename($file), $content, $threadId);
                return;
            }

            $sent = 0;
            $messages = $format === 'MarkdownText' ? (new TelegramMarkdown())->messages($content) : null;
            if ($messages === null) {
                $messages = [];
                for ($offset = 0, $length = mb_strlen($content); $offset < $length; $offset += 4096) {
                    $messages[] = ['text' => mb_substr($content, $offset, 4096), 'entities' => []];
                }
            }
            foreach ($messages as $message) {
                try {
                    $this->telegram->sendMessage(
                        $token,
                        $recipient,
                        $message['text'],
                        $format === 'MarkdownText' ? null : $format,
                        $threadId,
                        $message['entities'],
                    );
                    $sent++;
                } catch (TelegramException $e) {
                    $message = $sent > 0 ? sprintf('Отправлено частей: %d. ', $sent) . $e->getMessage() : $e->getMessage();
                    throw new TelegramException($message, $e->httpStatus(), $e);
                }
            }
        });
    }
}
