<?php

declare(strict_types=1);

namespace DigestBot\Service\OpenAi;

use DigestBot\Repository\UsageRepository;
use DigestBot\Service\Gigachat\GigachatException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

final class OpenAiClient
{
    public function __construct(
        private readonly ?ClientInterface $http = null,
        private readonly ?UsageRepository $usage = null,
    ) {
    }

    /** @param array<string, mixed> $credential */
    public static function endpoint(array $credential): string
    {
        $url = trim((string) ($credential['openai_api_url'] ?? ''));
        if ($url === '' || !empty($credential['openai_full_url']) || str_ends_with(rtrim($url, '/'), '/chat/completions')) {
            return $url;
        }

        return rtrim($url, '/') . '/chat/completions';
    }

    /**
     * @param array<string, mixed> $credential
     * @param list<array{role: string, content: string}> $messages
     * @return array{answer: string, model: string, prompt_tokens: int, completion_tokens: int, truncated: bool}
     */
    public function chat(array $credential, array $messages, string $model, int $maxTokens, float $temperature, ?int $maxAnswerChars): array
    {
        $url = self::endpoint($credential);
        $key = trim((string) ($credential['api_key'] ?? ''));
        if ($url === '' || $key === '' || $model === '' || $messages === []) {
            throw new GigachatException('Проверьте адрес API, ключ, модель и содержимое запроса.');
        }

        $this->usage?->record('gigachat_request');
        try {
            $response = ($this->http ?? new Client())->request('POST', $url, [
                'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
                'json' => [
                    'model' => $model,
                    'messages' => $messages,
                    'temperature' => max(0.0, min(2.0, $temperature)),
                    'max_tokens' => max(1, $maxTokens),
                    'stream' => false,
                ],
                'connect_timeout' => 10,
                'timeout' => 120,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new GigachatException('Нет связи с провайдером ИИ. Проверьте адрес API и соединение.', 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new GigachatException(match ($status) {
                401 => 'Ключ API отклонён (401). Проверьте ключ подключения.',
                403 => 'Доступ к модели запрещён (403). Проверьте права ключа.',
                404 => 'Модель или адрес API не найдены (404).',
                429 => 'Провайдер ИИ ограничил запросы (429). Повторите позже.',
                default => 'Провайдер ИИ вернул ошибку HTTP ' . $status . '.',
            }, $status);
        }

        $data = json_decode((string) $response->getBody(), true);
        $answer = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($answer) || trim($answer) === '') {
            throw new GigachatException('Провайдер ИИ вернул ответ без текста. ' . self::emptyResponseDetails($data, $maxTokens));
        }

        $truncated = $maxAnswerChars !== null && mb_strlen($answer) > $maxAnswerChars;
        if ($truncated) {
            $answer = mb_substr($answer, 0, max(0, $maxAnswerChars));
        }

        return [
            'answer' => $answer,
            'model' => (string) ($data['model'] ?? $model),
            'prompt_tokens' => (int) ($data['usage']['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($data['usage']['completion_tokens'] ?? 0),
            'truncated' => $truncated,
        ];
    }

    private static function emptyResponseDetails(mixed $data, int $maxTokens): string
    {
        if (!is_array($data)) {
            return 'Диагностика: ответ не является JSON-объектом.';
        }

        $choices = $data['choices'] ?? null;
        $choice = is_array($choices) && is_array($choices[0] ?? null) ? $choices[0] : [];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        $finishReason = $choice['finish_reason'] ?? null;
        $finish = match ($finishReason) {
            'stop', 'length', 'content_filter', 'tool_calls', 'function_call' => $finishReason,
            null => 'не указана',
            default => 'другая',
        };
        $content = match (true) {
            !array_key_exists('content', $message) => 'отсутствует',
            $message['content'] === null => 'null',
            is_string($message['content']) && trim($message['content']) === '' => 'пустая строка',
            default => 'не текст',
        };
        $reasoning = array_key_exists('reasoning_content', $message) || array_key_exists('reasoning', $message)
            ? 'присутствует' : 'отсутствует';
        $details = [
            'вариантов ответа: ' . (is_array($choices) ? count($choices) : 0),
            'причина завершения: ' . $finish,
            'content: ' . $content,
            'поле рассуждений: ' . $reasoning,
            'лимит ответа: ' . max(1, $maxTokens),
        ];

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        foreach (['prompt_tokens' => 'токены запроса', 'completion_tokens' => 'токены ответа'] as $key => $label) {
            if (isset($usage[$key]) && is_int($usage[$key]) && $usage[$key] >= 0) {
                $details[] = $label . ': ' . $usage[$key];
            }
        }
        $reasoningTokens = $usage['completion_tokens_details']['reasoning_tokens'] ?? null;
        if (is_int($reasoningTokens) && $reasoningTokens >= 0) {
            $details[] = 'токены рассуждений: ' . $reasoningTokens;
        }

        return 'Диагностика: ' . implode('; ', $details) . '.';
    }
}
