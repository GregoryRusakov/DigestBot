<?php

declare(strict_types=1);

namespace DigestBot\Service\Telegram;

use DigestBot\Repository\UsageRepository;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Тонкая обёртка над Bot API: getMe, getUpdates, sendMessage, sendDocument.
 * Токен передаётся в каждый вызов и никогда не пишется в лог.
 */
final class TelegramClient
{
    private const CONNECT_TIMEOUT_SECONDS = 5;
    private const REQUEST_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly string $apiUrl = 'https://api.telegram.org',
        private readonly ?ClientInterface $http = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?string $proxy = null,
        private readonly ?UsageRepository $usage = null,
    ) {
    }

    /** @param array<string, mixed> $bot */
    public function forBot(array $bot): self
    {
        if (empty($bot['telegram_proxy_enabled'])) {
            return new self($this->apiUrl, $this->http, $this->logger, null, $this->usage);
        }

        $host = trim((string) ($bot['telegram_proxy_host'] ?? ''));
        $port = filter_var($bot['telegram_proxy_port'] ?? null, FILTER_VALIDATE_INT);
        if (!preg_match('/\A[a-zA-Z0-9](?:[a-zA-Z0-9.-]*[a-zA-Z0-9])?\z/D', $host) || strlen($host) > 253
            || $port === false || $port < 1 || $port > 65535) {
            throw new TelegramException('Укажите корректные адрес и порт HTTP-прокси.');
        }

        return new self($this->apiUrl, $this->http, $this->logger, 'http://' . $host . ':' . $port, $this->usage);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMe(string $token): array
    {
        return $this->call($token, 'getMe');
    }

    /**
     * Чаты, из которых боту недавно писали. Помогает найти chat_id:
     * приватный чат узнаётся только после первого сообщения боту.
     *
     * @return list<array{id: string, title: string, type: string}>
     */
    public function recentChats(string $token, int $limit = 10): array
    {
        $updates = $this->call($token, 'getUpdates', ['limit' => 100, 'timeout' => 0]);
        $chats = [];

        foreach (is_array($updates) ? $updates : [] as $update) {
            $chat = $update['message']['chat'] ?? null;

            if (!is_array($chat)) {
                continue;
            }

            $id = (string) ($chat['id'] ?? '');

            if ($id === '' || isset($chats[$id])) {
                continue;
            }

            $name = trim(implode(' ', array_filter([
                (string) ($chat['first_name'] ?? ''),
                (string) ($chat['last_name'] ?? ''),
            ])));

            $title = (string) ($chat['title'] ?? '');
            if ($title === '') {
                $title = (string) ($chat['username'] ?? '');
            }
            if ($title === '' && $name !== '') {
                $title = $name;
            }

            $chats[$id] = [
                'id' => $id,
                'title' => $title !== '' ? $title : $id,
                'type' => (string) ($chat['type'] ?? ''),
            ];

            if (count($chats) >= $limit) {
                break;
            }
        }

        return array_values($chats);
    }

    /** @param callable(string, ?int): void $send */
    public function sendToChats(string $chatIds, callable $send): void
    {
        $chats = array_map('trim', explode(',', $chatIds));
        if (in_array('', $chats, true)) {
            throw new TelegramException('Укажите chat_id каждого получателя через запятую.');
        }

        $recipients = [];
        foreach ($chats as $recipient) {
            $chatId = $recipient;
            $threadId = null;
            if (!str_starts_with($recipient, '@') && str_contains($recipient, '_')) {
                if (!preg_match('/\A(-?\d+)_([1-9]\d*)\z/D', $recipient, $parts)
                    || ($threadId = filter_var($parts[2], FILTER_VALIDATE_INT)) === false) {
                    throw new TelegramException('Неверный формат получателя: ' . $recipient . '. Укажите chat_id_thread_id.');
                }
                $chatId = $parts[1];
            }
            $recipients[] = [$recipient, $chatId, $threadId];
        }

        $sent = [];
        $errors = [];
        foreach ($recipients as [$recipient, $chatId, $threadId]) {
            try {
                $send($chatId, $threadId);
                $sent[] = $recipient;
            } catch (TelegramException $e) {
                $errors[] = sprintf('%s: %s', $recipient, $e->getMessage());
            }
        }

        if ($errors !== []) {
            $message = $sent === [] ? '' : 'Отправлено в чаты: ' . implode(', ', $sent) . '. ';
            throw new TelegramException($message . 'Ошибки отправки: ' . implode('; ', $errors));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function sendMessage(
        string $token,
        string $chatId,
        string $text,
        ?string $parseMode = null,
        ?int $threadId = null,
        ?array $entities = null,
    ): array {
        if (trim($chatId) === '') {
            throw new TelegramException('Не указан chat_id получателя.');
        }

        if (trim($text) === '') {
            throw new TelegramException('Текст сообщения пуст.');
        }

        $params = [
            'chat_id' => trim($chatId),
            'text' => $text,
            'disable_web_page_preview' => true,
        ];

        if ($parseMode !== null && $parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }

        if ($entities !== null && $entities !== []) {
            $params['entities'] = $entities;
        }

        if ($threadId !== null) {
            $params['message_thread_id'] = $threadId;
        }

        $result = $this->call($token, 'sendMessage', $params);
        $this->usage?->record('telegram_message');

        return $result;
    }

    /**
     * Отправляет текст как файл — без ограничения в 4096 символов.
     *
     * @return array<string, mixed>
     */
    public function sendDocument(
        string $token,
        string $chatId,
        string $filename,
        string $content,
        ?int $threadId = null,
    ): array {
        if (trim($chatId) === '') {
            throw new TelegramException('Не указан chat_id получателя.');
        }

        $multipart = [
            ['name' => 'chat_id', 'contents' => trim($chatId)],
            ['name' => 'document', 'contents' => $content, 'filename' => $filename],
        ];

        if ($threadId !== null) {
            $multipart[] = ['name' => 'message_thread_id', 'contents' => (string) $threadId];
        }

        $result = $this->send($token, 'sendDocument', ['multipart' => $multipart]);
        $this->usage?->record('telegram_message');

        return $result;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function call(string $token, string $method, array $params = []): array
    {
        $options = $params === [] ? [] : ['json' => $params];

        return $this->send($token, $method, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function send(string $token, string $method, array $options): array
    {
        $token = trim($token);

        if ($token === '') {
            throw new TelegramException('В подключении нет токена бота.');
        }

        $options += [
            'timeout' => self::REQUEST_TIMEOUT_SECONDS,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
            'http_errors' => false,
        ];

        if ($this->proxy !== null) {
            $options['proxy'] = $this->proxy;
        }

        $url = rtrim($this->apiUrl, '/') . '/bot' . $token . '/' . $method;

        try {
            $response = $this->client()->request('POST', $url, $options);
        } catch (GuzzleException $e) {
            $error = str_replace($token, '[скрыто]', $e->getMessage());
            $this->logger?->warning('Telegram: нет связи с API', ['method' => $method, 'error' => $error]);

            throw new TelegramException(
                'Нет связи с api.telegram.org: ' . $error . '. Проверьте подключение к интернету или прокси.',
                0,
                $e,
            );
        }

        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getBody(), true);

        if (!is_array($body)) {
            throw new TelegramException(sprintf('Неожиданный ответ Telegram (HTTP %d).', $status), $status);
        }

        if (($body['ok'] ?? false) !== true) {
            $description = (string) ($body['description'] ?? 'без пояснений');
            $this->logger?->warning('Telegram: API вернул ошибку', [
                'method' => $method,
                'status' => $status,
                'description' => $description,
            ]);

            throw new TelegramException(self::humanize($description, $status), $status);
        }

        /** @var array<string, mixed> $result */
        $result = is_array($body['result'] ?? null) ? $body['result'] : [];

        return $result;
    }

    private function client(): ClientInterface
    {
        return $this->http ?? new Client();
    }

    private static function humanize(string $description, int $status): string
    {
        $lower = mb_strtolower($description);

        if ($status === 401 || str_contains($lower, 'unauthorized')) {
            return 'Токен бота неверен или отозван. Возьмите новый у @BotFather.';
        }

        if (str_contains($lower, 'chat not found')) {
            return 'Чат не найден. Проверьте chat_id. Если это личный чат, получатель должен открыть именно этого бота и нажать «Запустить» или отправить ему сообщение.';
        }

        if (str_contains($lower, 'bot was blocked') || str_contains($lower, 'user is deactivated')) {
            return 'Получатель заблокировал бота — сообщение не доставить.';
        }

        if (str_contains($lower, 'not enough rights') || str_contains($lower, 'chat_write_forbidden')) {
            return 'У бота нет прав писать в этот чат. Добавьте бота в чат и дайте право отправлять сообщения.';
        }

        if (str_contains($lower, "can't use getupdates") || str_contains($lower, 'webhook is active')) {
            return 'У бота включён webhook — список чатов так не получить. Отключите webhook или возьмите chat_id вручную.';
        }

        if (str_contains($lower, 'message thread not found')) {
            return 'Тема (thread_id) не найдена в этом чате.';
        }

        if (str_contains($lower, "can't parse entities")) {
            return 'Telegram не разобрал разметку — проверьте HTML/MarkdownV2 в тексте ответа.';
        }

        return 'Telegram ответил: ' . $description;
    }
}
