<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;
use Throwable;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\BotRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Gigachat\AnswerWriter;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Gigachat\GigachatException;
use DigestBot\Service\Prompt\PromptRenderer;
use DigestBot\Service\Schedule\Schedule;
use DigestBot\Service\Telegram\DigestSender;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Service\Telegram\TelegramException;
use DigestBot\Support\Env;
use DigestBot\Support\Session;

final class BotController
{
    private const DEFAULT_MAX_TOKENS = 20000;

    /**
     * Порядок вкладок карточки бота. После сохранения человек остаётся на той,
     * где нажимал кнопку, — вкладка приходит скрытым полем _tab.
     */
    private const TABS = ['general', 'catalog', 'telegram', 'gigachat', 'prompt', 'schedule'];

    /** Поля, доступные обычному пользователю. */
    private const USER_EDITABLE_FIELDS = [
        'name', 'slug', 'description', 'enabled', 'timezone', 'gigachat_credential_id',
        'schedule_mode', 'cron_expr', 'interval_seconds',
        'system_prompt', 'prompt_template', 'catalog_max_chars', 'answer_max_chars',
        'catalog_max_files', 'catalog_sort', 'catalog_new_files_only',
        'telegram_credential_id', 'telegram_chat_id', 'telegram_thread_id',
        'telegram_parse_mode', 'telegram_markdown_input', 'telegram_send_mode',
        'telegram_text_before', 'telegram_text_after',
    ];
    private const USER_EDITABLE_TABS = ['general', 'catalog', 'prompt', 'gigachat', 'telegram', 'schedule'];

    public function __construct(
        private readonly BotRepository $bots,
        private readonly CredentialRepository $credentials,
        private readonly AuditRepository $audit,
        private readonly AuditController $journal,
        private readonly CatalogScanner $scanner,
        private readonly PromptRenderer $renderer,
        private readonly TelegramClient $telegram,
        private readonly GigachatClient $gigachat,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Twig $twig,
        private readonly UserRepository $users,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        $response = $response->withHeader('Cache-Control', 'no-store');
        $isAdmin = $this->auth->isAdmin();
        $cookieName = 'bot_owner_' . hash('sha256', $this->userId() ?? '');
        $queryOwner = $request->getQueryParams()['owner'] ?? null;
        $savedOwner = $request->getCookieParams()[$cookieName] ?? null;
        $ownerFilter = $isAdmin && is_string($queryOwner)
            ? trim($queryOwner)
            : ($isAdmin && is_string($savedOwner) ? trim($savedOwner) : '');
        if ($isAdmin && is_string($queryOwner) && strlen($ownerFilter) <= 128) {
            $response = $response->withAddedHeader('Set-Cookie', $cookieName . '=' . rawurlencode($ownerFilter)
                . '; Max-Age=31536000; Path=/; HttpOnly; SameSite=Lax');
        }
        $bots = $isAdmin && $ownerFilter === ''
            ? $this->bots->all()
            : $this->bots->allForOwner($isAdmin ? $ownerFilter : ($this->userId() ?? ''));

        return $this->twig->render($response, 'bots/index.twig', [
            'bots' => array_map(static function (array $bot): array {
                $bot['schedule_display'] = Schedule::fromExpression($bot['cron_expr']);
                return $bot;
            }, $bots),
            'owners' => $isAdmin ? $this->users->ownerOptions() : [],
            'filter_owner' => $ownerFilter,
            'migrate_owner_filter' => $isAdmin && !is_string($queryOwner) && !is_string($savedOwner),
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->renderForm($response, $this->emptyBot(), true);
    }

    public function store(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $body['telegram_parse_mode'] ??= 'MarkdownText';
        $body['owner_id'] ??= $this->userId();
        $data = $this->mapInput($body);

        $tab = $this->tabFromBody($body);
        $errors = $this->validate($data);
        $this->validateOwner($data, $errors);

        if ($errors !== []) {
            return $this->renderForm($response, array_merge($this->emptyBot(), $data), true, $errors, ['active_tab' => $tab]);
        }

        if ($this->bots->findBySlug((string) $data['slug']) !== null) {
            $errors[] = 'Бот с таким идентификатором уже есть.';

            return $this->renderForm($response, array_merge($this->emptyBot(), $data), true, $errors, ['active_tab' => $tab]);
        }

        $id = $this->bots->create($data);
        $this->audit->log($this->userId(), 'bot.created', 'bot', $id, ['name' => $data['name']]);
        $this->session->flash('success', sprintf('Бот «%s» создан.', $data['name']));

        return $this->redirect($response, '/bots/' . $id . '#' . $tab);
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $bot = $this->findAccessibleBot($request, (string) $args['id']);

        $journal = $this->auth->isAdmin() ? $this->journal->journalData($request->getQueryParams(), (string) $bot['id']) : null;

        return $this->renderForm($response, $bot, false, [], ['journal' => $journal]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $bot = $this->findAccessibleBot($request, $id);

        $body = (array) $request->getParsedBody();
        $data = $this->mapInput($body);
        if ($this->auth->isAdmin() && !array_key_exists('owner_id', $body)) {
            $data['owner_id'] = $bot['owner_id'];
        }

        // Запрещённые пользователю поля восстанавливаем из базы даже при подмене запроса.
        if (!$this->auth->isAdmin()) {
            $data = $this->keepAdministratorFields($data, $bot);
        }
        if ($data['schedule_mode'] !== 'interval' && !array_key_exists('interval_minutes', $body)) {
            $data['interval_seconds'] = $bot['interval_seconds'];
        }
        // Старое сложное расписание сохраняется, пока его явно не заменили.
        if ($data['schedule_mode'] === 'cron' && $data['cron_expr'] === null
            && $data['schedule_hour'] === '' && $data['schedule_minute'] === '' && $data['schedule_days'] === []
            && $bot['schedule_mode'] === 'cron' && Schedule::fromExpression($bot['cron_expr']) === null) {
            $data['cron_expr'] = $bot['cron_expr'];
        }
        $data['telegram_note'] = $bot['telegram_note'];
        if (!array_key_exists('telegram_thread_id', $body)) {
            $data['telegram_thread_id'] = $bot['telegram_thread_id'];
        }
        foreach (['telegram_proxy_enabled', 'telegram_proxy_host', 'telegram_proxy_port'] as $field) {
            $data[$field] = $bot[$field];
        }
        $data['save_meta'] = $bot['save_meta'];
        $data['gigachat_temperature'] = $bot['gigachat_temperature'];
        $data['gigachat_max_tokens'] = $bot['gigachat_max_tokens'];
        $data['gigachat_model'] = $bot['gigachat_model'];

        $tab = $this->tabFromBody($body);
        if (!$this->auth->isAdmin() && !in_array($tab, self::USER_EDITABLE_TABS, true)) {
            $tab = 'prompt';
        }

        $errors = $this->validate($data);
        $this->validateOwner($data, $errors);

        $sameSlug = $this->bots->findBySlug((string) $data['slug']);
        if ($sameSlug !== null && (string) $sameSlug['id'] !== $id) {
            $errors[] = 'Бот с таким идентификатором уже есть.';
        }

        if ($errors !== []) {
            return $this->renderForm($response, array_merge($bot, $data), false, $errors, ['active_tab' => $tab]);
        }

        $this->bots->update($id, $data);
        $this->audit->log($this->userId(), 'bot.updated', 'bot', $id, ['name' => $data['name']]);
        $this->session->flash('success', 'Настройки сохранены.');

        return $this->redirect($response, '/bots/' . $id . '#' . $tab);
    }

    public function destroy(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $bot = $this->bots->find($id);

        if ($bot === null) {
            throw new HttpNotFoundException($request, 'Бот не найден.');
        }

        $this->bots->delete($id);
        $this->audit->log($this->userId(), 'bot.deleted', 'bot', $id, ['name' => $bot['name']]);
        $this->session->flash('success', sprintf('Бот «%s» удалён.', $bot['name']));

        return $this->redirect($response, '/bots');
    }

    public function toggle(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $bot = $this->bots->find($id);

        if ($bot === null) {
            throw new HttpNotFoundException($request, 'Бот не найден.');
        }

        $enabled = (int) $bot['enabled'] !== 1;
        $this->bots->setEnabled($id, $enabled);
        $this->audit->log($this->userId(), $enabled ? 'bot.enabled' : 'bot.disabled', 'bot', $id);
        $this->session->flash('success', $enabled ? 'Бот включён.' : 'Бот выключен.');

        return $this->redirect($response, '/bots');
    }

    public function duplicate(Request $request, Response $response, array $args): Response
    {
        $newId = $this->bots->duplicate((string) $args['id']);

        if ($newId === null) {
            throw new HttpNotFoundException($request, 'Бот не найден.');
        }

        $this->audit->log($this->userId(), 'bot.duplicated', 'bot', $newId, ['source' => $args['id']]);
        $this->session->flash('success', 'Создана копия бота.');

        return $this->redirect($response, '/bots/' . $newId);
    }

    /**
     * @param array<string, mixed> $bot
     * @param list<string> $errors
     * @param array<string, mixed> $extra
     */
    private function renderForm(Response $response, array $bot, bool $isNew, array $errors = [], array $extra = []): Response
    {
        $schedule = array_key_exists('schedule_hour', $bot)
            ? ['hour' => $bot['schedule_hour'], 'minute' => $bot['schedule_minute'], 'days' => $bot['schedule_days']]
            : Schedule::fromExpression($bot['cron_expr'] ?? null);
        if (!$isNew && $this->auth->isAdmin() && !array_key_exists('journal', $extra)) {
            $extra['journal'] = $this->journal->journalData([], (string) $bot['id']);
        }

        return $this->twig->render($response, 'bots/form.twig', array_merge([
            'bot' => $bot,
            'schedule' => $schedule,
            'is_new' => $isNew,
            'errors' => $errors,
            'active_tab' => $this->auth->isAdmin() ? 'general' : 'prompt',
            'can_edit' => $this->auth->isAdmin(),
            'catalog_result' => null,
            'prompt_preview' => null,
            'telegram_check' => null,
            'telegram_digest' => null,
            'run_result' => null,
            'run_notice' => null,
            'journal' => null,
            'gigachat_credentials' => $this->credentials->options('gigachat'),
            'telegram_credentials' => $this->credentials->options('telegram'),
            'owners' => $this->auth->isAdmin() ? $this->users->ownerOptions() : [],
        ], $extra));
    }

    public function checkCatalog(Request $request, Response $response, array $args): Response
    {
        $bot = $this->findAccessibleBot($request, (string) $args['id']);

        $data = $this->actionData($bot, (array) $request->getParsedBody());
        $scan = $this->scanner->scan($data);

        return $this->renderForm($response, $data, false, [], [
            'active_tab' => 'catalog',
            'catalog_result' => $scan,
        ]);
    }

    public function previewPrompt(Request $request, Response $response, array $args): Response
    {
        $bot = $this->bots->find((string) $args['id']);

        if ($bot === null) {
            throw new HttpNotFoundException($request, 'Бот не найден.');
        }

        $data = array_merge($bot, $this->mapInput((array) $request->getParsedBody()));
        $scan = $this->scanner->scan($data);
        $preview = $this->renderer->render($data, $scan['files'], null, (int) ($data['catalog_max_chars'] ?? 60000));

        return $this->renderForm($response, $data, false, [], [
            'active_tab' => 'prompt',
            'catalog_result' => $scan,
            'prompt_preview' => $preview,
        ]);
    }

    public function run(Request $request, Response $response, array $args): Response
    {
        $bot = $this->findAccessibleBot($request, (string) $args['id']);

        $body = (array) $request->getParsedBody();
        $data = $this->actionData($bot, $body);
        $data['gigachat_max_tokens'] = $bot['gigachat_max_tokens'];
        $scan = $this->scanner->scan($data);
        $preview = $this->renderer->render($data, $scan['files'], null, (int) ($data['catalog_max_chars'] ?? 60000));

        return $this->renderForm($response, $data, false, [], [
            'active_tab' => $this->tabFromBody($body) === 'telegram' ? 'telegram' : 'prompt',
            'catalog_result' => $scan,
            'prompt_preview' => $preview,
            'run_result' => $this->executePrompt($data, $scan, $preview, $this->userId()),
        ]);
    }

    /**
     * Синхронный запуск: собрать каталог, собрать промпт и спросить GigaChat.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $scan
     * @param array<string, mixed> $preview
     * @return array<string, mixed>
     */
    public function executePrompt(array $data, array $scan, array $preview, ?string $userId, string $trigger = 'manual'): array
    {
        $result = [
            'ok' => false,
            'error' => null,
            'answer' => null,
            'model' => null,
            'tokens' => 0,
            'seconds' => 0.0,
            'truncated' => false,
            'save_notice' => null,
            'save_error' => null,
            'answer_path' => null,
        ];

        if (($scan['error'] ?? null) !== null) {
            $result['error'] = (string) $scan['error'];

            return $result;
        }

        $credentialId = (string) ($data['gigachat_credential_id'] ?? '');

        if ($credentialId === '') {
            $result['error'] = 'Выберите подключение на вкладке «Провайдер ИИ» и сохраните настройки.';

            return $result;
        }

        $credential = $this->credentials->find($credentialId);

        if ($credential === null || (string) $credential['type'] !== 'gigachat') {
            $result['error'] = 'Подключение провайдера ИИ не найдено — возможно, его удалили.';

            return $result;
        }

        $model = trim((string) ($credential['gigachat_model'] ?? ''));
        if ($model === '') {
            $result['error'] = 'Укажите модель провайдера ИИ в настройках подключения.';

            return $result;
        }

        try {
            $payload = $this->credentials->payload($credential);
        } catch (Throwable) {
            $result['error'] = 'Не удалось расшифровать ключи провайдера ИИ. Проверьте APP_KEY.';

            return $result;
        }

        $started = microtime(true);

        try {
            $answer = $this->gigachat->chat(
                $payload,
                $preview['messages'],
                $model,
                (int) ($payload['max_tokens'] ?? $credential['gigachat_max_tokens'] ?? self::DEFAULT_MAX_TOKENS),
                (float) ($payload['temperature'] ?? $credential['gigachat_temperature'] ?? 0.3),
                $data['answer_max_chars'] === null ? null : (int) $data['answer_max_chars'],
            );
        } catch (GigachatException $e) {
            $result['error'] = $e->getMessage();

            return $result;
        }

        $result['ok'] = true;
        $result['answer'] = $answer['answer'];
        $result['truncated'] = $answer['truncated'];
        $result['model'] = $answer['model'];
        $result['tokens'] = $answer['prompt_tokens'] + $answer['completion_tokens'];
        $result['seconds'] = round(microtime(true) - $started, 1);

        $answerDir = trim((string) ($data['answer_dir'] ?? ''));
        if ($answerDir !== '') {
            try {
                $writer = new AnswerWriter(dirname(__DIR__, 3));
                $path = $writer->save($answerDir, $answer['answer'], (string) ($data['timezone'] ?? 'UTC'));
                $result['save_notice'] = 'Ответ сохранён: ' . $path;
                $result['answer_path'] = $path;
            } catch (Throwable $e) {
                $result['save_error'] = 'Ответ получен, но не сохранён. ' . $e->getMessage();
            }
        }

        $this->audit->log($userId, 'bot.run', 'bot', (string) ($data['id'] ?? ''), [
            'model' => $answer['model'],
            'tokens' => $result['tokens'],
            'trigger' => $trigger,
        ]);

        return $result;
    }

    public function sendDigest(Request $request, Response $response, array $args): Response
    {
        $bot = $this->findAccessibleBot($request, (string) $args['id']);

        $data = $this->actionData($bot, (array) $request->getParsedBody());
        foreach (['telegram_proxy_enabled', 'telegram_proxy_host', 'telegram_proxy_port'] as $field) {
            $data[$field] = $bot[$field];
        }
        $result = ['error' => null, 'notice' => null];
        try {
            $sender = new DigestSender(dirname(__DIR__, 3), $this->telegram);
            $file = $sender->latest((string) $data['answer_dir']);
            if ($file === null) {
                $result['notice'] = 'Нечего отправлять: в каталоге ответов нет файлов.';
            } else {
                $credentialId = (string) ($data['telegram_credential_id'] ?? '');
                $credential = $credentialId === '' ? null : $this->credentials->find($credentialId);
                if ($credential === null || (string) $credential['type'] !== 'telegram') {
                    throw new \RuntimeException('Выберите подключение Telegram.');
                }
                if (trim((string) $data['telegram_chat_id']) === '') {
                    throw new \RuntimeException('Укажите получателя (номер chat_id).');
                }
                try {
                    $payload = $this->credentials->payload($credential);
                } catch (Throwable) {
                    throw new \RuntimeException('Не удалось расшифровать токен подключения. Проверьте APP_KEY.');
                }
                $sender = new DigestSender(dirname(__DIR__, 3), $this->telegram->forBot($payload + $data));
                $sender->send(
                    $file,
                    (string) ($payload['bot_token'] ?? ''),
                    (string) $data['telegram_chat_id'],
                    (string) $data['telegram_send_mode'],
                    !empty($data['telegram_markdown_input']) ? 'MarkdownText' : (string) $data['telegram_parse_mode'],
                    (string) $data['telegram_text_before'],
                    (string) $data['telegram_text_after'],
                );
                $result['notice'] = 'Дайджест отправлен: ' . basename($file);
                $this->audit->log($this->userId(), 'bot.digest_sent', 'bot', (string) $bot['id'], [
                    'file' => basename($file),
                    'trigger' => 'manual',
                ]);
            }
        } catch (\RuntimeException $e) {
            $result['error'] = $e->getMessage();
        }

        return $this->renderForm($response, $data, false, [], [
            'active_tab' => 'telegram',
            'telegram_digest' => $result,
        ]);
    }

    /**
     * Проверка подключения Telegram: getMe, затем пробное сообщение в chat_id.
     * Если chat_id пуст — показываем чаты, где боту уже писали.
     */
    public function checkTelegram(Request $request, Response $response, array $args): Response
    {
        $bot = $this->findAccessibleBot($request, (string) $args['id']);

        $data = $this->actionData($bot, (array) $request->getParsedBody());
        foreach (['telegram_proxy_enabled', 'telegram_proxy_host', 'telegram_proxy_port'] as $field) {
            $data[$field] = $bot[$field];
        }
        $check = $this->verifyTelegram($data);
        if ($check['sent']) {
            $this->audit->log($this->userId(), 'bot.telegram_test_sent', 'bot', (string) $bot['id']);
        }

        // Нашли ровно один чат — сразу подставляем его в поле, чтобы человеку
        // осталось только сохранить настройки.
        if (($check['suggested_chat_id'] ?? '') !== '') {
            $data['telegram_chat_id'] = $check['suggested_chat_id'];
        }

        return $this->renderForm($response, $data, false, [], [
            'active_tab' => 'telegram',
            'telegram_check' => $check,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function verifyTelegram(array $data): array
    {
        $result = [
            'ok' => false,
            'error' => null,
            'notice' => null,
            'bot' => null,
            'chats' => [],
            'sent' => false,
            'suggested_chat_id' => '',
        ];

        $credentialId = (string) ($data['telegram_credential_id'] ?? '');

        if ($credentialId === '') {
            return ['error' => 'Сначала выберите подключение Telegram и сохраните настройки.'] + $result;
        }

        $credential = $this->credentials->find($credentialId);

        if ($credential === null || (string) $credential['type'] !== 'telegram') {
            return ['error' => 'Подключение Telegram не найдено — возможно, его удалили.'] + $result;
        }

        try {
            $payload = $this->credentials->payload($credential);
        } catch (Throwable) {
            return ['error' => 'Не удалось расшифровать токен подключения. Проверьте APP_KEY.'] + $result;
        }

        $token = trim((string) ($payload['bot_token'] ?? ''));

        if ($token === '') {
            return ['error' => 'В подключении нет токена бота. Откройте «Подключения» и задайте его.'] + $result;
        }

        try {
            $telegram = $this->telegram->forBot($payload + $data);
            $me = $telegram->getMe($token);
            $result['bot'] = [
                'id' => (string) ($me['id'] ?? ''),
                'name' => (string) ($me['first_name'] ?? ''),
                'username' => (string) ($me['username'] ?? ''),
            ];
        } catch (TelegramException $e) {
            return ['error' => $e->getMessage()] + $result;
        }

        $result['ok'] = true;
        $chatId = trim((string) ($data['telegram_chat_id'] ?? ''));

        try {
            if ($chatId === '') {
                $result['chats'] = $telegram->recentChats($token);
                $username = $result['bot']['username'] ?? '';

                if ($result['chats'] === []) {
                    $result['notice'] = $username !== ''
                        ? sprintf(
                            'Бот @%s на связи, но переписки не видно. Откройте https://t.me/%s, напишите любое слово и отправьте тестовое сообщение снова.',
                            $username,
                            $username,
                        )
                        : 'Бот на связи, но переписки не видно. Напишите боту в Telegram любое слово и отправьте тестовое сообщение снова.';

                    return $result;
                }

                if (count($result['chats']) === 1) {
                    $chat = $result['chats'][0];
                    $result['suggested_chat_id'] = $chat['id'];
                    $result['notice'] = sprintf(
                        'chat_id найден и подставлен в поле: %s (%s). Сохраните настройки, затем проверьте ещё раз.',
                        $chat['id'],
                        $chat['title'],
                    );

                    return $result;
                }

                $result['notice'] = 'Нашлось несколько чатов — выберите нужный в таблице ниже, впишите в поле и сохраните.';

                return $result;
            }

            $telegram->sendToChats($chatId, function (string $recipient, ?int $threadId) use ($telegram, $token): void {
                $telegram->sendMessage(
                    $token,
                    $recipient,
                    'DigestBot: проверка связи. Канал Telegram готов.',
                    null,
                    $threadId,
                );
            });

            $result['sent'] = true;
            $result['notice'] = sprintf('Проверочное сообщение отправлено в чаты: %s.', $chatId);
        } catch (TelegramException $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBot(): array
    {
        return [
            'id' => '',
            'name' => '',
            'slug' => '',
            'description' => '',
            'enabled' => 1,
            'timezone' => Env::get('TZ', 'UTC'),
            'owner_id' => $this->userId(),
            'gigachat_credential_id' => '',
            'gigachat_model' => 'GigaChat',
            'gigachat_temperature' => 0.3,
            'gigachat_max_tokens' => self::DEFAULT_MAX_TOKENS,
            'answer_max_chars' => 20000,
            'system_prompt' => '',
            'prompt_template' => '',
            'catalog_path' => '',
            'catalog_recursive' => 0,
            'catalog_include_glob' => '*.txt',
            'catalog_exclude_glob' => '',
            'catalog_max_files' => 2,
            'catalog_max_chars' => 100000,
            'catalog_sort' => 'mtime',
            'catalog_new_files_only' => 1,
            'catalog_zip' => 0,
            'answer_dir' => '',
            'answer_timezone' => Env::get('TZ', 'UTC'),
            'save_meta' => 0,
            'telegram_credential_id' => '',
            'telegram_chat_id' => '',
            'telegram_thread_id' => '',
            'telegram_parse_mode' => 'HTML',
            'telegram_markdown_input' => 1,
            'telegram_send_mode' => 'auto',
            'telegram_note' => '',
            'telegram_text_before' => '',
            'telegram_text_after' => '',
            'telegram_proxy_enabled' => 0,
            'telegram_proxy_host' => '127.0.0.1',
            'telegram_proxy_port' => 18080,
            'schedule_mode' => 'cron',
            'cron_expr' => '0 7 * * *',
            'interval_seconds' => '',
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function mapInput(array $body): array
    {
        $text = static fn (string $key): string => trim((string) ($body[$key] ?? ''));
        $int = static fn (string $key, int $default): int => isset($body[$key]) && $body[$key] !== ''
            ? max(0, (int) $body[$key])
            : $default;
        $bool = static fn (string $key): int => isset($body[$key]) && (string) $body[$key] !== '0' ? 1 : 0;

        $temperature = (float) ($body['gigachat_temperature'] ?? 0.3);
        $temperature = max(0.0, min(2.0, $temperature));

        $credential = static fn (string $key): ?string => ($value = trim((string) ($body[$key] ?? ''))) === '' ? null : $value;

        $threadId = trim((string) ($body['telegram_thread_id'] ?? ''));
        $interval = $text('interval_minutes');
        $hour = $text('schedule_hour');
        $minute = $text('schedule_minute');
        $days = is_array($body['schedule_days'] ?? null) ? $body['schedule_days'] : [];
        $cron = Schedule::expression($hour, $minute, $days);

        // В форме флажок обратный: отмечен «Отключён» → бот выключен.
        if (array_key_exists('disabled', $body)) {
            $enabled = 0;
        } elseif (array_key_exists('enabled', $body)) {
            $enabled = $bool('enabled');
        } else {
            $enabled = 1;
        }

        return [
            'name' => $text('name'),
            'slug' => BotRepository::slugify($text('slug') !== '' ? $text('slug') : $text('name')),
            'description' => $text('description'),
            'enabled' => $enabled,
            'timezone' => $text('timezone') !== '' ? $text('timezone') : 'UTC',
            'owner_id' => $credential('owner_id'),
            'gigachat_credential_id' => $credential('gigachat_credential_id'),
            'gigachat_model' => 'GigaChat',
            'gigachat_temperature' => $temperature,
            'gigachat_max_tokens' => self::DEFAULT_MAX_TOKENS,
            'answer_max_chars' => $text('answer_max_chars') === '' ? null : max(1, (int) $text('answer_max_chars')),
            'system_prompt' => $text('system_prompt'),
            'prompt_template' => (string) ($body['prompt_template'] ?? ''),
            'catalog_path' => $text('catalog_path'),
            'catalog_recursive' => $bool('catalog_recursive'),
            'catalog_include_glob' => $text('catalog_include_glob') !== '' ? $text('catalog_include_glob') : '*.txt',
            'catalog_exclude_glob' => $text('catalog_exclude_glob'),
            'catalog_max_files' => $int('catalog_max_files', 20),
            'catalog_max_chars' => $int('catalog_max_chars', 60000),
            'catalog_sort' => in_array($text('catalog_sort'), ['name', 'mtime'], true) ? $text('catalog_sort') : 'mtime',
            'catalog_new_files_only' => $bool('catalog_new_files_only'),
            'catalog_zip' => $bool('catalog_zip'),
            'answer_dir' => $text('answer_dir'),
            'answer_timezone' => $text('timezone') !== '' ? $text('timezone') : 'UTC',
            'save_meta' => $bool('save_meta'),
            'telegram_credential_id' => $credential('telegram_credential_id'),
            'telegram_chat_id' => $text('telegram_chat_id'),
            'telegram_thread_id' => $threadId === '' ? null : (int) $threadId,
            'telegram_parse_mode' => in_array($text('telegram_parse_mode'), ['HTML', 'MarkdownV2'], true)
                ? $text('telegram_parse_mode')
                : 'HTML',
            'telegram_markdown_input' => $text('telegram_parse_mode') === 'MarkdownText' ? 1 : 0,
            'telegram_send_mode' => in_array($text('telegram_send_mode'), ['text', 'document', 'auto'], true)
                ? $text('telegram_send_mode')
                : 'auto',
            'telegram_note' => mb_substr($text('telegram_note'), 0, 200),
            'telegram_text_before' => (string) ($body['telegram_text_before'] ?? ''),
            'telegram_text_after' => (string) ($body['telegram_text_after'] ?? ''),
            'telegram_proxy_enabled' => 0,
            'telegram_proxy_host' => '127.0.0.1',
            'telegram_proxy_port' => 18080,
            'schedule_mode' => in_array($text('schedule_mode'), ['cron', 'interval', 'manual'], true)
                ? $text('schedule_mode')
                : 'manual',
            'cron_expr' => $cron,
            'schedule_hour' => $hour,
            'schedule_minute' => $minute,
            'schedule_days' => $days,
            'interval_minutes' => $interval,
            'interval_seconds' => Schedule::intervalSeconds($interval),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function validate(array $data): array
    {
        $errors = [];

        if ($data['name'] === '' || mb_strlen((string) $data['name']) > 120) {
            $errors[] = 'Название обязательно и не длиннее 120 символов.';
        }

        if ($data['slug'] === '' || $data['slug'] === 'bot') {
            $errors[] = 'Идентификатор не должен быть пустым.';
        }

        if ((int) $data['catalog_max_chars'] < 1000) {
            $errors[] = 'Максимум символов в запросе должен быть не меньше 1000.';
        }

        try {
            new \DateTimeZone((string) $data['timezone']);
        } catch (Throwable) {
            $errors[] = 'Укажите действительный часовой пояс, например Asia/Yekaterinburg.';
        }

        if ($data['schedule_mode'] === 'cron' && $data['cron_expr'] === null) {
            $errors[] = 'Укажите часы от 0 до 23, минуты от 0 до 59 и выберите хотя бы один день недели.';
        }

        if ($data['schedule_mode'] === 'interval' && $data['interval_seconds'] === null) {
            $errors[] = 'Укажите интервал целым числом минут, не меньше пяти.';
        }

        return $errors;
    }

    /** @param array<string, mixed> $data @param list<string> $errors */
    private function validateOwner(array $data, array &$errors): void
    {
        if ($data['owner_id'] === null || $this->users->findById((string) $data['owner_id']) === null) {
            $errors[] = 'Выберите существующего владельца бота.';
        }
    }

    /**
     * Оставляет за пользователем только разрешённые поля, прочие восстанавливает
     * из записи в базе.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function keepAdministratorFields(array $data, array $current): array
    {
        foreach ($data as $field => $value) {
            if (in_array($field, self::USER_EDITABLE_FIELDS, true) || !array_key_exists($field, $current)) {
                continue;
            }

            $data[$field] = $current[$field];
        }

        return $data;
    }

    /** @param array<string, mixed> $bot @param array<string, mixed> $body @return array<string, mixed> */
    private function actionData(array $bot, array $body): array
    {
        $data = $this->mapInput($body);
        if (!$this->auth->isAdmin()) {
            $data = $this->keepAdministratorFields($data, $bot);
            if (!array_key_exists('schedule_mode', $body)) {
                $schedule = Schedule::fromExpression($bot['cron_expr']);
                $data['schedule_mode'] = $bot['schedule_mode'];
                $data['cron_expr'] = $bot['cron_expr'];
                $data['interval_seconds'] = $bot['interval_seconds'];
                $data['schedule_hour'] = $schedule['hour'] ?? '';
                $data['schedule_minute'] = $schedule['minute'] ?? '';
                $data['schedule_days'] = $schedule['days'] ?? [];
                $data['interval_minutes'] = $bot['interval_seconds'] === null ? '' : (string) ($bot['interval_seconds'] / 60);
            }
        }

        return array_merge($bot, $data);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function tabFromBody(array $body): string
    {
        $tab = (string) ($body['_tab'] ?? '');

        return in_array($tab, self::TABS, true) ? $tab : 'general';
    }

    private function userId(): ?string
    {
        $user = $this->auth->user();

        return $user === null ? null : (string) $user['id'];
    }

    /** @return array<string, mixed> */
    private function findAccessibleBot(Request $request, string $id): array
    {
        $bot = $this->bots->find($id);
        $userId = $this->userId();
        if ($bot === null || (!$this->auth->isAdmin() && ($userId === null || (string) ($bot['owner_id'] ?? '') !== $userId))) {
            throw new HttpNotFoundException($request, 'Бот не найден.');
        }

        return $bot;
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
