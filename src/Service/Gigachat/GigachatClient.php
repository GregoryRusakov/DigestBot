<?php

declare(strict_types=1);

namespace DigestBot\Service\Gigachat;

use DigestBot\Repository\UsageRepository;
use DigestBot\Service\OpenAi\OpenAiClient;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Минимальный клиент GigaChat: OAuth-токен и запрос в /chat/completions.
 * Сертификат Sber (Russian Trusted Root CA) берётся из resources/certs.
 */
final class GigachatClient
{
    private const CONNECT_TIMEOUT_SECONDS = 10;
    private const REQUEST_TIMEOUT_SECONDS = 120;

    public function __construct(
        private readonly ?string $caBundle = null,
        private readonly ?ClientInterface $http = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?UsageRepository $usage = null,
    ) {
    }

    /**
     * Короткий запрос одной строкой — для проверки доступности.
     *
     * @param array<string, mixed> $credential payload подключения
     * @return array{answer: string, model: string, prompt_tokens: int, completion_tokens: int, truncated: bool}
     */
    public function ask(
        array $credential,
        string $prompt,
        string $model = 'GigaChat',
        int $maxTokens = 80,
        ?string $system = null,
        float $temperature = 0.1,
    ): array {
        $messages = [];

        if ($system !== null && trim($system) !== '') {
            $messages[] = ['role' => 'system', 'content' => $system];
        }

        $messages[] = ['role' => 'user', 'content' => $prompt];

        return $this->chat($credential, $messages, $model, $maxTokens, $temperature);
    }

    /**
     * @param array<string, mixed> $credential payload подключения
     * @param list<array{role: string, content: string}> $messages
     * @return array{answer: string, model: string, prompt_tokens: int, completion_tokens: int, truncated: bool}
     */
    public function chat(
        array $credential,
        array $messages,
        string $model = 'GigaChat',
        int $maxTokens = 2000,
        float $temperature = 0.3,
        ?int $maxAnswerChars = null,
    ): array {
        if (($credential['provider_type'] ?? 'gigachat') === 'openai') {
            return (new OpenAiClient($this->http, $this->usage))->chat(
                $credential, $messages, $model, $maxTokens, $temperature, $maxAnswerChars,
            );
        }

        $token = $this->accessToken($credential);

        $apiUrl = rtrim((string) ($credential['api_url'] ?? ''), '/');

        if ($apiUrl === '') {
            throw new GigachatException('В подключении не указан адрес API.');
        }

        if ($messages === []) {
            throw new GigachatException('Запрос к провайдеру ИИ пуст.');
        }

        $body = [
            'model' => $model !== '' ? $model : 'GigaChat',
            'messages' => $messages,
            'temperature' => max(0.0, min(2.0, $temperature)),
            'max_tokens' => max(1, $maxTokens),
            'stream' => false,
        ];

        $this->usage?->record('gigachat_request');
        $response = $this->request('POST', $apiUrl . '/chat/completions', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => $body,
        ], 'chat');

        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data)) {
            throw new GigachatException(sprintf('Провайдер ИИ вернул не JSON (HTTP %d).', $response->getStatusCode()), $response->getStatusCode());
        }

        $answer = $data['choices'][0]['message']['content'] ?? null;

        if (!is_string($answer) || trim($answer) === '') {
            throw new GigachatException('Провайдер ИИ ответил без текста. Проверьте модель и тарифную область.');
        }

        $truncated = $maxAnswerChars !== null && mb_strlen($answer) > $maxAnswerChars;
        if ($truncated) {
            $answer = mb_substr($answer, 0, max(0, $maxAnswerChars));
        }

        return [
            'answer' => $answer,
            'truncated' => $truncated,
            'model' => (string) ($data['model'] ?? $body['model']),
            'prompt_tokens' => (int) ($data['usage']['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($data['usage']['completion_tokens'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $credential
     */
    public function accessToken(array $credential): string
    {
        $clientId = trim((string) ($credential['client_id'] ?? ''));
        $clientSecret = trim((string) ($credential['client_secret'] ?? ''));
        $authUrl = trim((string) ($credential['auth_url'] ?? ''));

        if ($clientId === '') {
            throw new GigachatException('В подключении нет client_id.');
        }

        $combined = self::looksCombined($clientId);

        if (!$combined && $clientSecret === '') {
            throw new GigachatException('В подключении нет client_id или client_secret.');
        }

        if ($authUrl === '') {
            throw new GigachatException('В подключении не указан адрес авторизации.');
        }

        $scope = trim((string) ($credential['scope'] ?? ''));
        $scope = $scope !== '' ? $scope : 'GIGACHAT_API_PERS';

        $response = $this->request('POST', $authUrl, [
            'headers' => [
                // В личном кабинете Sber выдают готовую base64-строку «client_id:client_secret».
                // Её отправляем как есть; иначе собираем из двух полей.
                'Authorization' => 'Basic ' . ($combined ? $clientId : base64_encode($clientId . ':' . $clientSecret)),
                'RqUID' => Uuid::uuid4()->toString(),
                'Content-Type' => 'application/x-www-form-urlencoded',
                'Accept' => 'application/json',
            ],
            'form_params' => [
                'scope' => $scope,
                'grant_type' => 'client_credentials',
            ],
        ], 'oauth');

        $data = json_decode((string) $response->getBody(), true);
        $token = is_array($data) ? (string) ($data['access_token'] ?? '') : '';

        if ($token === '') {
            throw new GigachatException('Провайдер ИИ не выдал токен. Проверьте тарифную область и срок действия ключей.');
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function request(string $method, string $url, array $options, string $stage): \Psr\Http\Message\ResponseInterface
    {
        $options += [
            'timeout' => self::REQUEST_TIMEOUT_SECONDS,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'http_errors' => false,
            'verify' => $this->verifyOption(),
        ];

        try {
            $response = $this->client()->request($method, $url, $options);
        } catch (GuzzleException $e) {
            $message = $e->getMessage();
            $this->logger?->warning('GigaChat: запрос не выполнен', ['stage' => $stage, 'error' => $message]);

            if (stripos($message, 'certificate') !== false || stripos($message, 'SSL') !== false) {
                throw new GigachatException(
                    'Не удалось проверить сертификат Sber. Положите корневой сертификат Russian Trusted Root CA в resources/certs/russian_trusted_root_ca.pem.',
                    0,
                    $e,
                );
            }

            throw new GigachatException('Нет связи с провайдером ИИ. Проверьте выход в интернет из контейнера.', 0, $e);
        }

        $status = $response->getStatusCode();

        if ($status >= 400) {
            $data = json_decode((string) $response->getBody(), true);
            $description = self::describeError($data);
            $this->logger?->warning('GigaChat: API вернул ошибку', [
                'stage' => $stage,
                'status' => $status,
                'description' => $description,
            ]);

            throw new GigachatException(self::humanize($status, $description, $stage), $status);
        }

        return $response;
    }

    /**
     * @param mixed $data
     */
    private static function describeError(mixed $data): string
    {
        if (!is_array($data)) {
            return '';
        }

        foreach (['message', 'error_description', 'error', 'description'] as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_array($value) && isset($value['message']) && is_string($value['message'])) {
                return trim($value['message']);
            }
        }

        return '';
    }

    private static function humanize(int $status, string $description, string $stage): string
    {
        $tail = $description !== '' ? ' Ответ сервера: ' . $description : '';

        if ($stage === 'oauth' && in_array($status, [400, 401, 403], true)) {
            return 'Ключи провайдера ИИ не приняты (HTTP ' . $status . '). Проверьте client_id, client_secret и тарифную область.' . $tail;
        }

        return match (true) {
            $status === 401 => 'Токен провайдера ИИ отклонён (401). Пересохраните подключение.' . $tail,
            $status === 403 => 'Доступ к модели запрещён (403). Проверьте тарифную область и права ключа.' . $tail,
            $status === 404 => 'Модель или адрес API не найдены (404).' . $tail,
            $status === 429 => 'Провайдер ИИ ограничил частоту запросов (429). Повторите позже.' . $tail,
            $status >= 500 => 'Провайдер ИИ недоступен (HTTP ' . $status . '). Попробуйте позже.' . $tail,
            default => 'Провайдер ИИ ответил ошибкой HTTP ' . $status . '.' . $tail,
        };
    }

    /**
     * true, если в client_id лежит готовая base64-строка «client_id:client_secret».
     */
    private static function looksCombined(string $clientId): bool
    {
        $decoded = base64_decode($clientId, true);

        return $decoded !== false && str_contains($decoded, ':');
    }

    private function verifyOption(): bool|string    {
        $bundle = $this->caBundle;

        return $bundle !== null && $bundle !== '' && is_file($bundle) ? $bundle : true;
    }

    private function client(): ClientInterface
    {
        return $this->http ?? new Client();
    }
}
