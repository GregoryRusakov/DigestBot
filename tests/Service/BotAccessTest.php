<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DigestBot\Http\Controller\AuditController;
use DigestBot\Http\Controller\BotController;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\BotRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Security\Crypto;
use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Prompt\PromptRenderer;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Support\Session;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class BotAccessTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previousSession;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->previousSession;
        parent::tearDown();
    }

    public function testUserCanSavePromptAndTelegramTextsButCannotChangeScheduleOrOtherSettings(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $body = [
            '_tab' => 'telegram', 'name' => 'Подмена', 'slug' => 'other', 'disabled' => '1',
            'system_prompt' => 'новая система', 'prompt_template' => 'новый промпт',
            'catalog_max_chars' => '12345', 'answer_max_chars' => '500',
            'telegram_text_before' => 'до', 'telegram_text_after' => 'после',
            'telegram_chat_id' => 'changed', 'answer_dir' => 'changed',
            'gigachat_max_tokens' => '99999',
            'schedule_mode' => 'interval', 'interval_minutes' => '5',
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody($body);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/bots/bot#telegram', $response->getHeaderLine('Location'));

        $bot = $pdo->query("SELECT * FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('Бот', $bot['name']);
        self::assertSame('digest-test', $bot['slug']);
        self::assertSame(1, (int) $bot['enabled']);
        self::assertSame('старый чат', $bot['telegram_chat_id']);
        self::assertSame('старый каталог', $bot['answer_dir']);
        self::assertSame(2000, (int) $bot['gigachat_max_tokens']);
        self::assertSame('cron', $bot['schedule_mode']);
        self::assertSame('30 9 * * 1,2', $bot['cron_expr']);
        self::assertSame(3600, (int) $bot['interval_seconds']);
        self::assertSame('новая система', $bot['system_prompt']);
        self::assertSame('новый промпт', $bot['prompt_template']);
        self::assertSame(12345, (int) $bot['catalog_max_chars']);
        self::assertSame(500, (int) $bot['answer_max_chars']);
        self::assertSame('до', $bot['telegram_text_before']);
        self::assertSame('после', $bot['telegram_text_after']);
    }

    public function testUserSeesReadOnlyScheduleAndEditableTelegramTexts(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/bots/bot');
        $html = (string) $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);

        self::assertCount(1, $xpath->query('//section[@data-panel="schedule"]/fieldset[@disabled]//select[@name="schedule_mode"]'));
        self::assertCount(1, $xpath->query('//section[@data-panel="schedule"]/fieldset[@disabled]//input[@name="schedule_hour"]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="gigachat"]//input[@name="gigachat_max_tokens"]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]/fieldset[@disabled]//textarea[@name="telegram_text_before" or @name="telegram_text_after"]'));
        self::assertCount(2, $xpath->query('//section[@data-panel="telegram"]/textarea | //section[@data-panel="telegram"]/label/textarea'));
        self::assertCount(1, $xpath->query('//section[@data-panel="telegram"]/fieldset[@disabled]//input[@name="telegram_chat_id"]'));
        self::assertCount(5, $xpath->query('//section[@data-panel]/p[contains(@class,"field-hint--restricted") and contains(text(),"Для изменения параметров обратитесь к администратору")]'));
        self::assertCount(0, $xpath->query('//section[@data-panel="prompt"]//fieldset[@disabled]'));
        self::assertLessThan(strpos($html, 'Для изменения параметров обратитесь к администратору', strpos($html, 'data-panel="telegram"')), strpos($html, 'name="telegram_text_after"'));
        foreach (['check-telegram', 'send-digest', 'run'] as $action) {
            $button = '//section[@data-panel="telegram"]//button[@formaction="/bots/bot/' . $action . '"]';
            self::assertCount(1, $xpath->query($button));
            self::assertCount(0, $xpath->query('//section[@data-panel="telegram"]//fieldset[@disabled]//button[@formaction="/bots/bot/' . $action . '"]'));
        }
    }

    public function testAdminCanSaveAndSeeOrdinaryMarkdownFormat(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'telegram', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'catalog_max_chars' => '60000', 'schedule_mode' => 'manual', 'telegram_parse_mode' => 'MarkdownText',
        ]);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        $bot = $pdo->query("SELECT telegram_parse_mode, telegram_markdown_input FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('HTML', $bot['telegram_parse_mode']);
        self::assertSame(1, (int) $bot['telegram_markdown_input']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', '/bots/bot');
        $html = (string) $controller->show($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//select[@name="telegram_parse_mode"]/option[@value="MarkdownText" and @selected]'));
    }

    public function testNewBotsDefaultToMarkdownWithoutChangingExistingBots(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();

        $html = (string) $controller->create($factory->createServerRequest('GET', '/bots/new'), $responses->createResponse())->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//select[@name="telegram_parse_mode"]/option[@value="MarkdownText" and @selected and text()="Markdown"]'));

        $request = $factory->createServerRequest('POST', '/bots')->withParsedBody([
            'name' => 'Новый бот', 'slug' => 'new-bot', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000',
        ]);
        self::assertSame(302, $controller->store($request, $responses->createResponse())->getStatusCode());
        self::assertSame(1, (int) $pdo->query("SELECT telegram_markdown_input FROM bots WHERE slug = 'new-bot'")->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT telegram_markdown_input FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testUserTelegramActionsUseSavedRecipientsAndConnection(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('telegram', 'Telegram', ['bot_token' => 'saved-token']);
        $statement = $pdo->prepare("UPDATE bots SET telegram_credential_id = ?, telegram_chat_id = 'safe-chat', answer_dir = 'tests/fixtures/digests', telegram_send_mode = 'text' WHERE id = 'bot'");
        $statement->execute([$id]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"ok":true,"result":{"id":1,"username":"bot"}}'),
            new Response(200, [], '{"ok":true,"result":{"message_id":1}}'),
            new Response(200, [], '{"ok":true,"result":{"message_id":2}}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', new TelegramClient('https://telegram.example', new Client(['handler' => $stack])));
        $body = [
            '_tab' => 'telegram', 'telegram_credential_id' => 'forged', 'telegram_chat_id' => 'other-chat',
            'answer_dir' => 'invalid/path', 'telegram_send_mode' => 'document',
            'telegram_text_before' => 'before', 'telegram_text_after' => 'after',
        ];
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/check-telegram')->withParsedBody($body);
        $response = $controller->checkTelegram($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('safe-chat', (string) $response->getBody());
        $response = $controller->sendDigest($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('Дайджест отправлен', (string) $response->getBody());
        self::assertCount(3, $history);
        foreach ([$history[1], $history[2]] as $call) {
            self::assertSame('/botsaved-token/sendMessage', $call['request']->getUri()->getPath());
            $payload = json_decode((string) $call['request']->getBody(), true);
            self::assertSame('safe-chat', $payload['chat_id']);
        }
        $digest = json_decode((string) $history[2]['request']->getBody(), true);
        self::assertStringContainsString('before', $digest['text']);
        self::assertStringContainsString('after', $digest['text']);
    }

    public function testUserCannotTestAnUnsavedRecipient(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET telegram_chat_id = '' WHERE id = 'bot'");
        $history = [];
        $stack = HandlerStack::create(new MockHandler([]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', new TelegramClient('https://telegram.example', new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/check-telegram')->withParsedBody(['telegram_chat_id' => 'other-chat']);
        $response = $controller->checkTelegram($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('Администратору нужно указать получателя', (string) $response->getBody());
        self::assertCount(0, $history);
    }

    public function testUserRunUsesSavedGigaChatConnectionAndCatalog(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('gigachat', 'GigaChat', [
            'client_id' => 'client', 'client_secret' => 'secret', 'auth_url' => 'https://auth.example/token',
            'api_url' => 'https://gigachat.example',
        ], 'Trusted-Model');
        $statement = $pdo->prepare("UPDATE bots SET gigachat_credential_id = ?, catalog_path = 'tests/fixtures/digests', answer_dir = '', gigachat_temperature = 0.3 WHERE id = 'bot'");
        $statement->execute([$id]);
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"access_token":"access"}'),
            new Response(200, [], '{"model":"Trusted-Model","choices":[{"message":{"content":"Ответ модели"}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'user', null, new GigachatClient(null, new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot/run')->withParsedBody([
            '_tab' => 'telegram', 'gigachat_credential_id' => 'forged', 'catalog_path' => 'invalid/path',
            'answer_dir' => 'tests/fixtures/digests', 'gigachat_temperature' => '2', 'prompt_template' => 'Промпт',
            'catalog_max_chars' => '60000',
        ]);
        $response = $controller->run($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertStringContainsString('Ответ модели', (string) $response->getBody());
        self::assertCount(2, $history);
        self::assertSame('gigachat.example', $history[1]['request']->getUri()->getHost());
        $payload = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertSame('Trusted-Model', $payload['model']);
        self::assertSame(0.3, $payload['temperature']);
    }

    public function testUserValidationErrorKeepsExistingFormAndSchedule(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'user');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'prompt', 'catalog_max_chars' => '1', 'prompt_template' => 'проверка',
            'telegram_text_before' => 'до', 'telegram_text_after' => 'после',
        ]);
        $html = (string) $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getBody();

        self::assertStringContainsString('Максимум символов в запросе должен быть не меньше 1000', $html);
        self::assertStringContainsString('action="/bots/bot"', $html);
        self::assertStringContainsString('name="schedule_hour" value="9"', $html);
        self::assertStringContainsString('name="schedule_minute" value="30"', $html);
    }

    public function testAdministratorCanStillEditSchedule(): void
    {
        $pdo = $this->database();
        $controller = $this->controller($pdo, 'admin');
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'schedule', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'interval', 'interval_minutes' => '15', 'catalog_max_chars' => '60000',
        ]);
        $response = $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot']);
        self::assertSame(302, $response->getStatusCode());
        $bot = $pdo->query("SELECT schedule_mode, interval_seconds FROM bots WHERE id = 'bot'")->fetch();
        self::assertSame('interval', $bot['schedule_mode']);
        self::assertSame(900, (int) $bot['interval_seconds']);
    }

    public function testConnectionTokenLimitIsUsedForManualAndScheduledRuns(): void
    {
        $pdo = $this->database();
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $id = $credentials->create('gigachat', 'ИИ', [
            'provider_type' => 'openai', 'openai_full_url' => true,
            'openai_api_url' => 'https://example.test/chat/completions', 'api_key' => 'key',
            'max_tokens' => 8192,
        ], 'model');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], '{"choices":[{"message":{"content":"ответ"}}]}'),
            new Response(200, [], '{"choices":[{"message":{"content":"ответ"}}]}'),
        ]));
        $stack->push(Middleware::history($history));
        $controller = $this->controller($pdo, 'admin', null, new GigachatClient(null, new Client(['handler' => $stack])));
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/bots/bot')->withParsedBody([
            '_tab' => 'gigachat', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000', 'gigachat_max_tokens' => '999',
            'gigachat_credential_id' => $id,
        ]);
        self::assertSame(302, $controller->update($request, (new ResponseFactory())->createResponse(), ['id' => 'bot'])->getStatusCode());
        $bot = (new BotRepository($pdo))->find('bot');
        self::assertSame(2000, (int) $bot['gigachat_max_tokens']);
        foreach (['manual', 'schedule'] as $trigger) {
            $result = $controller->executePrompt(
                $bot, ['error' => null], ['messages' => [['role' => 'user', 'content' => 'тест']]], null, $trigger,
            );
            self::assertTrue($result['ok']);
        }
        foreach ($history as $call) {
            self::assertSame(8192, json_decode((string) $call['request']->getBody(), true)['max_tokens']);
        }
    }

    public function testBotSaveDoesNotChangeLegacyTokenLimit(): void
    {
        $pdo = $this->database();
        $pdo->exec("UPDATE bots SET gigachat_max_tokens = 8192 WHERE id = 'bot'");
        $controller = $this->controller($pdo, 'admin');
        $body = [
            '_tab' => 'gigachat', 'name' => 'Бот', 'slug' => 'digest-test', 'timezone' => 'UTC',
            'schedule_mode' => 'manual', 'catalog_max_chars' => '60000',
        ];
        $factory = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $invalid = $factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body + ['gigachat_max_tokens' => '0']);
        self::assertSame(302, $controller->update($invalid, $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame(8192, (int) $pdo->query("SELECT gigachat_max_tokens FROM bots WHERE id = 'bot'")->fetchColumn());
        $request = $factory->createServerRequest('POST', '/bots/bot')->withParsedBody($body);
        self::assertSame(302, $controller->update($request, $responses->createResponse(), ['id' => 'bot'])->getStatusCode());
        self::assertSame(8192, (int) $pdo->query("SELECT gigachat_max_tokens FROM bots WHERE id = 'bot'")->fetchColumn());
    }

    public function testDashboardLinksAreOnlyAvailableToAdministrator(): void
    {
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $stats = ['bots' => 1, 'requests_today' => 1, 'sends_today' => 2, 'telegram' => 1, 'gigachat' => 1, 'next_run' => null];
        $context = ['stats' => $stats, 'migrated' => true, 'today' => '2026-12-08'];
        $user = $twig->getEnvironment()->render('home.twig', $context + ['current_user' => ['role' => 'user']]);
        $admin = $twig->getEnvironment()->render('home.twig', $context + ['current_user' => ['role' => 'admin']]);

        foreach (['/credentials#telegram', '/credentials#gigachat', '/journal?category=send'] as $link) {
            self::assertStringNotContainsString('href="' . $link, $user);
            self::assertStringContainsString('href="' . $link, $admin);
        }
        self::assertStringContainsString('href="/bots"', $user);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $migration) {
            $pdo->exec((string) file_get_contents($migration));
        }
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('user', 'user', 'hash', 'user', 1, 1)");
        $pdo->exec("INSERT INTO bots (id, slug, name, created_at, updated_at, schedule_mode, cron_expr, interval_seconds, telegram_chat_id, answer_dir)
            VALUES ('bot', 'digest-test', 'Бот', 1, 1, 'cron', '30 9 * * 1,2', 3600, 'старый чат', 'старый каталог')");
        return $pdo;
    }

    private function controller(PDO $pdo, string $role, ?TelegramClient $telegram = null, ?GigachatClient $gigachat = null): BotController
    {
        $audit = new AuditRepository($pdo);
        $users = new UserRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth($users, $audit, $session);
        $auth->login(['id' => 'user', 'username' => 'user', 'role' => $role]);
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $twig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'user', 'role' => $role]);
        return new BotController(
            new BotRepository($pdo), new CredentialRepository($pdo, new Crypto(str_repeat('a', 32))),
            $audit, new AuditController($audit, $users, $twig), new CatalogScanner(['*'], dirname(__DIR__, 2)), new PromptRenderer(),
            $telegram ?? new TelegramClient(), $gigachat ?? new GigachatClient(), $auth, $session, $twig,
        );
    }
}
