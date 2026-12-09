<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Gigachat;

use DigestBot\Http\Controller\AuditController;
use DigestBot\Http\Controller\BotController;
use DigestBot\Http\Controller\CredentialController;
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

final class GigachatCredentialModelTest extends TestCase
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

    public function testMigrationChoosesModelOfMostRecentlyUpdatedEnabledBot(): void
    {
        $pdo = $this->database();
        $pdo->exec("INSERT INTO credentials (id, type, name, payload_enc, created_at, updated_at) VALUES
            ('shared', 'gigachat', 'shared', '', 1, 1), ('empty', 'gigachat', 'empty', '', 1, 1),
            ('tg', 'telegram', 'tg', '', 1, 1)");
        $pdo->exec("INSERT INTO bots VALUES
            ('a', 'shared', 'GigaChat-2', 1, 100, NULL),
            ('b', 'shared', 'GigaChat-2-Pro', 1, 200, NULL),
            ('c', 'shared', 'GigaChat-2-Max', 0, 300, NULL),
            ('d', 'shared', 'GigaChat-3-Ultra', 1, 400, 1)");
        $this->migrate($pdo);

        $rows = $pdo->query('SELECT id, gigachat_model FROM credentials ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame(['empty' => 'GigaChat', 'shared' => 'GigaChat-2-Pro', 'tg' => null], $rows);
        self::assertSame('GigaChat-2-Max', $pdo->query("SELECT gigachat_model FROM bots WHERE id = 'c'")->fetchColumn());
    }

    public function testTemperatureMigrationChoosesExistingEnabledBot(): void
    {
        $pdo = $this->database();
        $pdo->exec('ALTER TABLE bots ADD COLUMN gigachat_temperature REAL NOT NULL DEFAULT 0.3');
        $pdo->exec("INSERT INTO credentials (id, type, name, payload_enc, created_at, updated_at) VALUES
            ('shared', 'gigachat', 'shared', '', 1, 1), ('empty', 'gigachat', 'empty', '', 1, 1),
            ('tg', 'telegram', 'tg', '', 1, 1)");
        $pdo->exec("INSERT INTO bots (id, gigachat_credential_id, gigachat_model, enabled, updated_at, deleted_at, gigachat_temperature) VALUES
            ('a', 'shared', 'GigaChat', 1, 100, NULL, 0.1),
            ('b', 'shared', 'GigaChat', 1, 200, NULL, 0.7),
            ('c', 'shared', 'GigaChat', 0, 300, NULL, 1.2),
            ('d', 'shared', 'GigaChat', 1, 400, 1, 1.5)");
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/migrations/0010_credential_temperature.sql'));
        $rows = $pdo->query('SELECT id, gigachat_temperature FROM credentials ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertEquals(['empty' => 0.3, 'shared' => 0.7, 'tg' => null], $rows);
    }

    public function testTokenLimitMigrationUsesMaximumAcrossBots(): void
    {
        $pdo = $this->database();
        $pdo->exec('ALTER TABLE bots ADD COLUMN gigachat_max_tokens INTEGER NOT NULL DEFAULT 2000');
        $pdo->exec("INSERT INTO credentials (id, type, name, payload_enc, created_at, updated_at) VALUES
            ('shared', 'gigachat', 'shared', '', 1, 1), ('empty', 'gigachat', 'empty', '', 1, 1)");
        $pdo->exec("INSERT INTO bots (id, gigachat_credential_id, enabled, updated_at, deleted_at, gigachat_max_tokens) VALUES
            ('a', 'shared', 1, 1, NULL, 4000), ('b', 'shared', 0, 2, NULL, 8000),
            ('c', 'shared', 1, 3, 1, 50000)");
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/migrations/0012_credential_max_tokens.sql'));
        $rows = $pdo->query('SELECT id, gigachat_max_tokens FROM credentials ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertEquals(['empty' => 20000, 'shared' => 8000], $rows);
    }

    public function testSavedConnectionModelIsUsedForTestsAndBotRuns(): void
    {
        $pdo = $this->database();
        $this->migrate($pdo);
        $pdo->exec('ALTER TABLE credentials ADD COLUMN gigachat_temperature REAL');
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $audit = new AuditRepository($pdo);
        $users = new UserRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth($users, $audit, $session);
        $auth->login(['id' => 'admin', 'role' => 'admin']);
        $twig = Twig::create(dirname(__DIR__, 3) . '/templates');
        $history = [];
        $responses = [];
        for ($i = 0; $i < 3; $i++) {
            $responses[] = $this->json(['access_token' => 'token']);
            $responses[] = $this->json(['choices' => [['message' => ['content' => 'ответ']]]]);
        }
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($history));
        $gigachat = new GigachatClient(null, new Client(['handler' => $stack]));
        $controller = new CredentialController($credentials, $audit, $auth, $session, $twig, $gigachat);
        $requests = new ServerRequestFactory();
        $responsesFactory = new ResponseFactory();
        $store = $requests->createServerRequest('POST', '/credentials')->withParsedBody([
            'type' => 'gigachat', 'name' => 'GigaChat', 'client_id' => 'id', 'client_secret' => 'secret',
            'scope' => 'GIGACHAT_API_PERS', 'auth_url' => 'https://auth.example', 'api_url' => 'https://api.example',
            'gigachat_model' => 'GigaChat-2-Max', 'max_tokens' => '6000',
        ]);
        self::assertSame(302, $controller->store($store, $responsesFactory->createResponse())->getStatusCode());
        $credential = $credentials->all('gigachat')[0];
        self::assertSame('GigaChat-2-Max', $credential['gigachat_model']);
        $legacyPayload = $credentials->payload($credential);
        unset($legacyPayload['temperature']);
        $credentials->update($credential['id'], $credential['name'], $legacyPayload, $credential['gigachat_model']);
        $pdo->exec('UPDATE credentials SET gigachat_temperature = 0.9');

        $update = $requests->createServerRequest('POST', '/credentials/' . $credential['id'])->withParsedBody([
            'name' => 'GigaChat', 'gigachat_model' => '__custom__', 'gigachat_model_custom' => 'Custom-Model',
        ]);
        self::assertSame(302, $controller->update($update, $responsesFactory->createResponse(), ['id' => $credential['id']])->getStatusCode());
        $credential = $credentials->find($credential['id']);
        self::assertSame('Custom-Model', $credential['gigachat_model']);
        self::assertSame('secret', $credentials->payload($credential)['client_secret']);
        $invalid = $requests->createServerRequest('POST', '/credentials/' . $credential['id'])->withParsedBody([
            'name' => 'GigaChat', 'gigachat_model' => '__custom__', 'gigachat_model_custom' => '',
        ]);
        $invalidResponse = $controller->update($invalid, $responsesFactory->createResponse(), ['id' => $credential['id']]);
        self::assertStringContainsString('Укажите модель провайдера ИИ', (string) $invalidResponse->getBody());
        self::assertSame('Custom-Model', $credentials->find($credential['id'])['gigachat_model']);

        $test = $requests->createServerRequest('POST', '/credentials/' . $credential['id'] . '/test');
        self::assertSame(200, $controller->test($test, $responsesFactory->createResponse(), ['id' => $credential['id']])->getStatusCode());

        $botController = new BotController(
            new BotRepository($pdo), $credentials, $audit, new AuditController($audit, $users, $twig),
            new CatalogScanner([]), new PromptRenderer(), new TelegramClient(), $gigachat, $auth, $session, $twig, $users,
        );
        $result = $botController->executePrompt(
            ['id' => 'bot', 'gigachat_credential_id' => $credential['id'], 'gigachat_model' => 'GigaChat', 'answer_max_chars' => null],
            ['error' => null], ['messages' => [['role' => 'user', 'content' => 'тест']]], null,
        );
        self::assertTrue($result['ok']);
        $scheduled = $botController->executePrompt(
            ['id' => 'bot', 'gigachat_credential_id' => $credential['id'], 'gigachat_model' => 'GigaChat-2', 'answer_max_chars' => null],
            ['error' => null], ['messages' => [['role' => 'user', 'content' => 'тест']]], null, 'schedule',
        );
        self::assertTrue($scheduled['ok']);
        self::assertSame('Custom-Model', json_decode((string) $history[1]['request']->getBody(), true)['model']);
        self::assertSame('Custom-Model', json_decode((string) $history[3]['request']->getBody(), true)['model']);
        self::assertSame('Custom-Model', json_decode((string) $history[5]['request']->getBody(), true)['model']);
        self::assertSame(6000, json_decode((string) $history[3]['request']->getBody(), true)['max_tokens']);
        self::assertSame(6000, json_decode((string) $history[5]['request']->getBody(), true)['max_tokens']);
        self::assertSame(0.9, json_decode((string) $history[1]['request']->getBody(), true)['temperature']);
        self::assertSame(0.9, json_decode((string) $history[3]['request']->getBody(), true)['temperature']);
        self::assertSame(0.9, json_decode((string) $history[5]['request']->getBody(), true)['temperature']);

        $edit = $controller->edit($requests->createServerRequest('GET', '/credentials/' . $credential['id']), $responsesFactory->createResponse(), ['id' => $credential['id']]);
        self::assertStringContainsString('name="gigachat_model_custom"', (string) $edit->getBody());
        self::assertStringContainsString('value="Custom-Model"', (string) $edit->getBody());
    }

    public function testOpenAiConnectionRunsWithSavedKeyAndModel(): void
    {
        $pdo = $this->database();
        $this->migrate($pdo);
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $audit = new AuditRepository($pdo);
        $users = new UserRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth($users, $audit, $session);
        $auth->login(['id' => 'admin', 'role' => 'admin']);
        $twig = Twig::create(dirname(__DIR__, 3) . '/templates');
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            $this->json(['model' => 'deepseek-chat', 'choices' => [['message' => ['content' => 'ответ']]], 'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2]]),
            $this->json(['choices' => [['message' => ['content' => 'ответ бота']]]]),
        ]));
        $stack->push(Middleware::history($history));
        $client = new GigachatClient(null, new Client(['handler' => $stack]));
        $controller = new CredentialController($credentials, $audit, $auth, $session, $twig, $client);
        $requests = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $store = $requests->createServerRequest('POST', '/credentials')->withParsedBody([
            'type' => 'gigachat', 'provider_type' => 'openai', 'name' => 'ИИ',
            'openai_api_url' => 'https://example.test/custom/path/?api-version=1', 'openai_model' => 'deepseek-chat', 'api_key' => 'secret-key', 'temperature' => '0.7', 'max_tokens' => '7000',
        ]);
        self::assertSame(302, $controller->store($store, $responses->createResponse())->getStatusCode());
        $credential = $credentials->all('gigachat')[0];
        self::assertStringNotContainsString('secret-key', (string) $credential['payload_enc']);
        $update = $requests->createServerRequest('POST', '/credentials/' . $credential['id'])->withParsedBody([
            'provider_type' => 'openai', 'name' => 'ИИ', 'openai_api_url' => 'https://example.test/custom/path/?api-version=1',
            'openai_model' => 'deepseek-chat', 'api_key' => '', 'temperature' => '0', 'max_tokens' => '9000',
        ]);
        self::assertSame(302, $controller->update($update, $responses->createResponse(), ['id' => $credential['id']])->getStatusCode());
        $credential = $credentials->find($credential['id']);
        self::assertSame('secret-key', $credentials->payload($credential)['api_key']);
        self::assertEquals(0.0, $credentials->payload($credential)['temperature']);
        self::assertSame(9000, $credentials->payload($credential)['max_tokens']);
        $edit = $controller->edit($requests->createServerRequest('GET', '/credentials/' . $credential['id']), $responses->createResponse(), ['id' => $credential['id']]);
        self::assertStringContainsString('name="temperature" value="0"', (string) $edit->getBody());
        self::assertStringContainsString('name="max_tokens" value="9000"', (string) $edit->getBody());
        $invalid = $requests->createServerRequest('POST', '/credentials/' . $credential['id'])->withParsedBody([
            'provider_type' => 'openai', 'name' => 'ИИ', 'openai_api_url' => 'https://example.test/custom/path/?api-version=1',
            'openai_model' => 'deepseek-chat', 'temperature' => '3', 'max_tokens' => '0',
        ]);
        $invalidHtml = (string) $controller->update($invalid, $responses->createResponse(), ['id' => $credential['id']])->getBody();
        self::assertStringContainsString('Укажите температуру от 0 до 2', $invalidHtml);
        self::assertStringContainsString('Максимум токенов ответа должен быть целым числом больше нуля', $invalidHtml);
        self::assertEquals(0, $credentials->payload($credentials->find($credential['id']))['temperature']);
        self::assertSame(9000, $credentials->payload($credentials->find($credential['id']))['max_tokens']);
        $test = $requests->createServerRequest('POST', '/credentials/' . $credential['id'] . '/test');
        $html = (string) $controller->test($test, $responses->createResponse(), ['id' => $credential['id']])->getBody();
        self::assertStringContainsString('ответ', $html);
        self::assertStringNotContainsString('secret-key', $html);

        $bot = new BotController(
            new BotRepository($pdo), $credentials, $audit, new AuditController($audit, $users, $twig),
            new CatalogScanner([]), new PromptRenderer(), new TelegramClient(), $client, $auth, $session, $twig, $users,
        );
        $result = $bot->executePrompt(
            ['id' => 'bot', 'gigachat_credential_id' => $credential['id'], 'gigachat_temperature' => 1.5, 'answer_max_chars' => null],
            ['error' => null], ['messages' => [['role' => 'user', 'content' => 'тест']]], null, 'schedule',
        );
        self::assertTrue($result['ok']);
        self::assertCount(2, $history);
        self::assertSame('https://example.test/custom/path/?api-version=1', (string) $history[0]['request']->getUri());
        self::assertSame('Bearer secret-key', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertSame(9000, json_decode((string) $history[0]['request']->getBody(), true)['max_tokens']);
        self::assertSame(9000, json_decode((string) $history[1]['request']->getBody(), true)['max_tokens']);
        self::assertEquals(0, json_decode((string) $history[0]['request']->getBody(), true)['temperature']);
        self::assertEquals(0, json_decode((string) $history[1]['request']->getBody(), true)['temperature']);
        self::assertSame('deepseek-chat', json_decode((string) $history[1]['request']->getBody(), true)['model']);
    }

    public function testLegacyConnectionShowsAndSavesFullAddress(): void
    {
        $pdo = $this->database();
        $this->migrate($pdo);
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), $audit, $session);
        $auth->login(['id' => 'admin', 'role' => 'admin']);
        $twig = Twig::create(dirname(__DIR__, 3) . '/templates');
        $controller = new CredentialController($credentials, $audit, $auth, $session, $twig, new GigachatClient());
        $id = $credentials->create('gigachat', 'ИИ', [
            'provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1', 'api_key' => 'key',
        ], 'model');
        $requests = new ServerRequestFactory();
        $responses = new ResponseFactory();
        $edit = $controller->edit($requests->createServerRequest('GET', '/credentials/' . $id), $responses->createResponse(), ['id' => $id]);
        self::assertStringContainsString('value="https://example.test/v1/chat/completions"', (string) $edit->getBody());
        $update = $requests->createServerRequest('POST', '/credentials/' . $id)->withParsedBody([
            'name' => 'ИИ', 'provider_type' => 'openai', 'openai_model' => 'model',
            'openai_api_url' => 'https://example.test/v1/chat/completions',
        ]);
        self::assertSame(302, $controller->update($update, $responses->createResponse(), ['id' => $id])->getStatusCode());
        $payload = $credentials->payload($credentials->find($id));
        self::assertTrue($payload['openai_full_url']);
        self::assertSame('https://example.test/v1/chat/completions', $payload['openai_api_url']);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE credentials (id TEXT PRIMARY KEY, type TEXT, name TEXT, payload_enc BLOB, created_at INTEGER, updated_at INTEGER)');
        $pdo->exec('CREATE TABLE bots (id TEXT, gigachat_credential_id TEXT, gigachat_model TEXT, enabled INTEGER, updated_at INTEGER, deleted_at INTEGER)');
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, payload TEXT, ip TEXT, created_at INTEGER)');
        return $pdo;
    }

    private function migrate(PDO $pdo): void
    {
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 3) . '/migrations/0009_credential_gigachat_model.sql'));
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
