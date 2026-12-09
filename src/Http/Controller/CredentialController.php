<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Security\Auth;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Gigachat\GigachatException;
use DigestBot\Service\OpenAi\OpenAiClient;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Service\Telegram\TelegramException;
use DigestBot\Support\Session;
use Throwable;

final class CredentialController
{
    private const TYPES = ['gigachat', 'telegram'];
    private const OPENAI_TEST_MAX_TOKENS = 16384;
    private const DEFAULT_MAX_TOKENS = 20000;
    private const GIGACHAT_MODELS = [
        'GigaChat-2', 'GigaChat-2-Pro', 'GigaChat-2-Max', 'GigaChat-3-Ultra',
        'GigaChat', 'GigaChat-Pro', 'GigaChat-Max',
    ];
    private const CUSTOM_MODEL = '__custom__';

    public function __construct(
        private readonly CredentialRepository $credentials,
        private readonly AuditRepository $audit,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Twig $twig,
        private readonly GigachatClient $gigachat,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'credentials/index.twig', [
            'credentials' => $this->credentials->options(),
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        $type = (string) ($request->getQueryParams()['type'] ?? 'gigachat');
        $type = in_array($type, self::TYPES, true) ? $type : 'gigachat';

        return $this->renderForm($response, [
            'id' => '',
            'type' => $type,
            'name' => '',
            'client_id' => '',
            'scope' => 'GIGACHAT_API_PERS',
            'auth_url' => 'https://ngw.devices.sberbank.ru:9443/api/v2/oauth',
            'api_url' => 'https://gigachat.devices.sberbank.ru/api/v1',
            'gigachat_model' => 'GigaChat',
            'provider_type' => 'gigachat',
            'openai_api_url' => '',
            'temperature' => 0.3,
            'max_tokens' => self::DEFAULT_MAX_TOKENS,
        ], true);
    }

    public function store(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $type = in_array((string) ($body['type'] ?? ''), self::TYPES, true) ? (string) $body['type'] : 'gigachat';
        $name = trim((string) ($body['name'] ?? ''));
        $botUsername = trim((string) ($body['bot_username'] ?? ''));
        $provider = (string) ($body['provider_type'] ?? 'gigachat');
        $model = $provider === 'openai' ? trim((string) ($body['openai_model'] ?? '')) : $this->modelInput($body);
        $temperature = $this->temperatureInput($body, 0.3);
        $maxTokens = $this->maxTokensInput($body, self::DEFAULT_MAX_TOKENS);

        $errors = [];
        if ($name === '') {
            $errors[] = 'Название обязательно.';
        }
        if ($type === 'gigachat' && $provider === 'gigachat'
            && trim((string) ($body['client_secret'] ?? '')) === ''
            && !self::isCombinedCredential((string) ($body['client_id'] ?? ''))
        ) {
            $errors[] = 'Укажите client_secret или вставьте готовые авторизационные данные в client_id.';
        }
        if ($type === 'gigachat') {
            $this->validateProvider($provider, $body, [], $errors);
            $this->validateModel($model, $errors);
            $this->validateTemperature($temperature, $errors);
            $this->validateMaxTokens($maxTokens, $errors);
        }
        if ($type === 'telegram' && trim((string) ($body['bot_token'] ?? '')) === '') {
            $errors[] = 'Укажите токен бота.';
        }
        if ($type === 'telegram' && $botUsername !== '' && !preg_match('/^@?[A-Za-z0-9_]{5,32}$/D', $botUsername)) {
            $errors[] = 'Username бота должен содержать от 5 до 32 латинских букв, цифр или знаков подчёркивания.';
        }
        $proxy = $this->proxyInput($body);
        if ($type === 'telegram') {
            $this->validateProxy($proxy, $errors);
        }

        if ($errors !== []) {
            return $this->renderForm(
                $response,
                ['id' => '', 'type' => $type, 'name' => $name, 'gigachat_model' => $model] + $body,
                true,
                $errors,
            );
        }

        $payload = $type === 'gigachat'
            ? [
                'client_id' => trim((string) ($body['client_id'] ?? '')),
                'client_secret' => trim((string) ($body['client_secret'] ?? '')),
                'scope' => trim((string) ($body['scope'] ?? 'GIGACHAT_API_PERS')),
                'auth_url' => trim((string) ($body['auth_url'] ?? '')),
                'api_url' => trim((string) ($body['api_url'] ?? '')),
                'provider_type' => $provider,
                'openai_api_url' => trim((string) ($body['openai_api_url'] ?? '')),
                'openai_full_url' => true,
                'api_key' => trim((string) ($body['api_key'] ?? '')),
                'temperature' => $temperature,
                'max_tokens' => $maxTokens,
            ]
            : ['bot_token' => trim((string) ($body['bot_token'] ?? '')), 'bot_username' => $botUsername] + $proxy;

        $id = $this->credentials->create($type, $name, $payload, $type === 'gigachat' ? $model : null);
        $this->audit->log($this->userId(), 'credential.created', 'credential', $id, ['type' => $type, 'name' => $name]);
        $this->session->flash('success', 'Подключение сохранено.');

        return $this->redirect($response, '/credentials');
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        $credential = $this->findOrFail($request, (string) $args['id']);

        return $this->renderForm($response, $this->formData($credential), false);
    }

    /**
     * Проверка доступности GigaChat: получаем токен и короткий ответ модели.
     */
    public function test(Request $request, Response $response, array $args): Response
    {
        $credential = $this->findOrFail($request, (string) $args['id']);

        $result = ['ok' => false, 'error' => null, 'answer' => null, 'model' => null, 'tokens' => null];

        if ((string) $credential['type'] !== 'gigachat') {
            return $this->renderForm($response, $this->formData($credential), false, [], [
                'gigachat_test' => ['error' => 'Тест доступности есть только у подключения провайдера ИИ.'] + $result,
            ]);
        }

        try {
            $payload = $this->credentials->payload($credential);
            $answer = $this->gigachat->ask(
                $payload,
                'Ответь одним коротким предложением: связь с провайдером ИИ работает.',
                (string) $credential['gigachat_model'],
                min(
                    (int) ($payload['max_tokens'] ?? $credential['gigachat_max_tokens'] ?? self::DEFAULT_MAX_TOKENS),
                    ($payload['provider_type'] ?? 'gigachat') === 'openai' ? self::OPENAI_TEST_MAX_TOKENS : 80,
                ),
                null,
                (float) ($payload['temperature'] ?? $credential['gigachat_temperature'] ?? 0.3),
            );
        } catch (GigachatException $e) {
            $result['error'] = $e->getMessage();
        } catch (Throwable) {
            $result['error'] = 'Не удалось расшифровать ключи подключения. Проверьте APP_KEY.';
        }

        if (isset($answer)) {
            $result['ok'] = true;
            $result['answer'] = $answer['answer'];
            $result['model'] = $answer['model'];
            $result['tokens'] = $answer['prompt_tokens'] + $answer['completion_tokens'];
        }

        $this->audit->log(
            $this->userId(),
            'credential.tested',
            'credential',
            (string) $credential['id'],
            ['type' => 'gigachat', 'ok' => $result['ok']],
        );

        return $this->renderForm($response, $this->formData($credential), false, [], [
            'gigachat_test' => $result,
        ]);
    }

    /**
     * Данные подключения для формы: секреты не отдаём.
     *
     * @param array<string, mixed> $credential
     * @return array<string, mixed>
     */
    private function formData(array $credential): array
    {
        $payload = $this->credentials->payload($credential);
        $legacy = [];
        if ((string) $credential['type'] === 'telegram' && !array_key_exists('telegram_proxy_enabled', $payload)) {
            $legacy = $this->credentials->legacyTelegramProxies((string) $credential['id']);
        }
        $proxy = $payload + (count($legacy) === 1 ? $legacy[0] : []);

        return array_merge($credential, [
            'client_id' => (string) ($payload['client_id'] ?? ''),
            'scope' => (string) ($payload['scope'] ?? 'GIGACHAT_API_PERS'),
            'auth_url' => (string) ($payload['auth_url'] ?? ''),
            'api_url' => (string) ($payload['api_url'] ?? ''),
            'provider_type' => (string) ($payload['provider_type'] ?? 'gigachat'),
            'openai_api_url' => OpenAiClient::endpoint($payload),
            'temperature' => $payload['temperature'] ?? $credential['gigachat_temperature'] ?? 0.3,
            'max_tokens' => $payload['max_tokens'] ?? $credential['gigachat_max_tokens'] ?? self::DEFAULT_MAX_TOKENS,
            'client_secret' => '',
            'bot_token' => '',
            'bot_username' => (string) ($payload['bot_username'] ?? ''),
            'telegram_proxy_enabled' => (int) ($proxy['telegram_proxy_enabled'] ?? 0),
            'telegram_proxy_host' => (string) ($proxy['telegram_proxy_host'] ?? '127.0.0.1'),
            'telegram_proxy_port' => (string) ($proxy['telegram_proxy_port'] ?? '18080'),
            'telegram_proxy_conflict' => count($legacy) > 1,
        ]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $credential = $this->findOrFail($request, $id);
        $body = (array) $request->getParsedBody();
        $name = trim((string) ($body['name'] ?? ''));
        $type = (string) $credential['type'];
        $payload = $this->credentials->payload($credential);
        if ($type === 'gigachat' && !$this->auth->isAdmin()) {
            unset($body['provider_type'], $body['api_url'], $body['openai_api_url'], $body['api_key']);
        }
        $botUsername = trim((string) ($body['bot_username'] ?? $payload['bot_username'] ?? ''));
        $proxy = $this->proxyInput($body);
        $provider = (string) ($body['provider_type'] ?? $payload['provider_type'] ?? 'gigachat');
        $model = $provider === 'openai'
            ? trim((string) ($body['openai_model'] ?? $credential['gigachat_model'] ?? ''))
            : $this->modelInput($body, (string) ($credential['gigachat_model'] ?? ''));
        $temperature = $this->temperatureInput($body, (float) ($payload['temperature'] ?? $credential['gigachat_temperature'] ?? 0.3));
        $maxTokens = $this->maxTokensInput($body, (int) ($payload['max_tokens'] ?? $credential['gigachat_max_tokens'] ?? self::DEFAULT_MAX_TOKENS));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Название обязательно.';
        }
        if ($type === 'gigachat') {
            $this->validateProvider($provider, $body, $payload, $errors);
            $this->validateModel($model, $errors);
            $this->validateTemperature($temperature, $errors);
            $this->validateMaxTokens($maxTokens, $errors);
        }
        if ($type === 'telegram' && $botUsername !== '' && !preg_match('/^@?[A-Za-z0-9_]{5,32}$/D', $botUsername)) {
            $errors[] = 'Username бота должен содержать от 5 до 32 латинских букв, цифр или знаков подчёркивания.';
        }
        if ($type === 'telegram' && array_key_exists('telegram_proxy_host', $body)) {
            $this->validateProxy($proxy, $errors);
        }

        if ($type === 'gigachat' && $provider === 'gigachat'
            && trim((string) ($body['client_secret'] ?? '')) === ''
            && ($payload['client_secret'] ?? '') === ''
            && !self::isCombinedCredential((string) ($body['client_id'] ?? $payload['client_id'] ?? ''))
        ) {
            $errors[] = 'Укажите client_secret или вставьте готовые авторизационные данные в client_id.';
        }

        if ($errors !== []) {
            return $this->renderForm($response, array_merge($this->formData($credential), $body, $proxy, ['gigachat_model' => $model]), false, $errors);
        }

        if ($type === 'gigachat') {
            $payload['provider_type'] = $provider;
            $payload['temperature'] = $temperature;
            $payload['max_tokens'] = $maxTokens;
            if ($provider === 'openai' && $this->auth->isAdmin()) {
                $payload['openai_api_url'] = trim((string) ($body['openai_api_url'] ?? OpenAiClient::endpoint($payload)));
                $payload['openai_full_url'] = true;
                $apiKey = trim((string) ($body['api_key'] ?? ''));
                if ($apiKey !== '') {
                    $payload['api_key'] = $apiKey;
                }
            }
            $payload['client_id'] = trim((string) ($body['client_id'] ?? $payload['client_id'] ?? ''));
            $payload['scope'] = trim((string) ($body['scope'] ?? $payload['scope'] ?? 'GIGACHAT_API_PERS'));
            $payload['auth_url'] = trim((string) ($body['auth_url'] ?? $payload['auth_url'] ?? ''));
            if ($this->auth->isAdmin()) {
                $payload['api_url'] = trim((string) ($body['api_url'] ?? $payload['api_url'] ?? ''));
            }

            $secret = trim((string) ($body['client_secret'] ?? ''));
            if ($secret !== '') {
                $payload['client_secret'] = $secret;
            }
        } else {
            $payload['bot_username'] = $botUsername;
            if (array_key_exists('telegram_proxy_host', $body)) {
                $payload = array_merge($payload, $proxy);
            }
            $token = trim((string) ($body['bot_token'] ?? ''));
            if ($token !== '') {
                $payload['bot_token'] = $token;
            }
        }

        $this->credentials->update($id, $name, $payload, $type === 'gigachat' ? $model : null);
        $this->audit->log($this->userId(), 'credential.updated', 'credential', $id, ['name' => $name]);
        $this->session->flash('success', 'Подключение обновлено.');

        return $this->redirect($response, '/credentials');
    }

    public function destroy(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $credential = $this->findOrFail($request, $id);

        if ($this->credentials->isUsedByBots($id)) {
            $this->session->flash('error', 'Подключение используется ботами — сначала отвяжите его.');

            return $this->redirect($response, '/credentials');
        }

        $this->credentials->delete($id);
        $this->audit->log($this->userId(), 'credential.deleted', 'credential', $id, ['name' => $credential['name']]);
        $this->session->flash('success', 'Подключение удалено.');

        return $this->redirect($response, '/credentials');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $errors
     * @param array<string, mixed> $extra
     */
    private function renderForm(Response $response, array $data, bool $isNew, array $errors = [], array $extra = []): Response
    {
        return $this->twig->render($response, 'credentials/form.twig', array_merge([
            'credential' => $data,
            'is_new' => $isNew,
            'errors' => $errors,
            'gigachat_test' => null,
            'gigachat_models' => self::GIGACHAT_MODELS,
        ], $extra));
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(Request $request, string $id): array
    {
        $credential = $this->credentials->find($id);

        if ($credential === null) {
            throw new HttpNotFoundException($request, 'Подключение не найдено.');
        }

        return $credential;
    }

    /**
     * В client_id лежит готовая base64-строка «client_id:client_secret» из кабинета Sber.
     */
    private static function isCombinedCredential(string $value): bool
    {
        $value = trim($value);

        if ($value === '') {
            return false;
        }

        $decoded = base64_decode($value, true);

        return $decoded !== false && str_contains($decoded, ':');
    }

    /** @param array<string, mixed> $body */
    private function modelInput(array $body, string $fallback = ''): string
    {
        $model = trim((string) ($body['gigachat_model'] ?? $fallback));
        return $model === self::CUSTOM_MODEL ? trim((string) ($body['gigachat_model_custom'] ?? '')) : $model;
    }

    /** @param list<string> $errors */
    private function validateModel(string $model, array &$errors): void
    {
        if ($model === '' || mb_strlen($model) > 120) {
            $errors[] = 'Укажите модель провайдера ИИ длиной не более 120 символов.';
        }
    }

    /** @param array<string, mixed> $body */
    private function temperatureInput(array $body, float $fallback): float|false
    {
        return array_key_exists('temperature', $body)
            ? filter_var($body['temperature'], FILTER_VALIDATE_FLOAT)
            : $fallback;
    }

    /** @param list<string> $errors */
    private function validateTemperature(float|false $temperature, array &$errors): void
    {
        if ($temperature === false || $temperature < 0 || $temperature > 2) {
            $errors[] = 'Укажите температуру от 0 до 2.';
        }
    }

    /** @param array<string, mixed> $body */
    private function maxTokensInput(array $body, int $fallback): int|false
    {
        return array_key_exists('max_tokens', $body)
            ? filter_var($body['max_tokens'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : $fallback;
    }

    /** @param list<string> $errors */
    private function validateMaxTokens(int|false $maxTokens, array &$errors): void
    {
        if ($maxTokens === false || $maxTokens < 1) {
            $errors[] = 'Максимум токенов ответа должен быть целым числом больше нуля.';
        }
    }

    /** @param array<string, mixed> $body @param array<string, mixed> $payload @param list<string> $errors */
    private function validateProvider(string $provider, array $body, array $payload, array &$errors): void
    {
        if (!in_array($provider, ['gigachat', 'openai'], true)) {
            $errors[] = 'Выберите тип провайдера ИИ.';
            return;
        }
        if ($provider !== 'openai') {
            return;
        }
        $url = trim((string) ($body['openai_api_url'] ?? $payload['openai_api_url'] ?? ''));
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            $errors[] = 'Укажите корректный адрес API без логина, пароля и фрагмента.';
        }
        if (trim((string) ($body['api_key'] ?? '')) === '' && trim((string) ($payload['api_key'] ?? '')) === '') {
            $errors[] = 'Укажите ключ API.';
        }
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function proxyInput(array $body): array
    {
        return [
            'telegram_proxy_enabled' => isset($body['telegram_proxy_enabled']) && (string) $body['telegram_proxy_enabled'] !== '0' ? 1 : 0,
            'telegram_proxy_host' => trim((string) ($body['telegram_proxy_host'] ?? '127.0.0.1')),
            'telegram_proxy_port' => trim((string) ($body['telegram_proxy_port'] ?? '18080')),
        ];
    }

    /** @param array<string, mixed> $proxy @param list<string> $errors */
    private function validateProxy(array $proxy, array &$errors): void
    {
        try {
            (new TelegramClient())->forBot($proxy);
        } catch (TelegramException $e) {
            $errors[] = $e->getMessage();
        }
    }

    private function userId(): ?string
    {
        $user = $this->auth->user();

        return $user === null ? null : (string) $user['id'];
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
