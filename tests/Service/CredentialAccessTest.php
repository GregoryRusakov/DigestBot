<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DI\Container;
use DigestBot\Http\Controller\CredentialController;
use DigestBot\Http\Middleware\AdminMiddleware;
use DigestBot\Http\Middleware\AuthMiddleware;
use DigestBot\Http\Middleware\GuestMiddleware;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Security\Crypto;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Support\Session;
use DOMDocument;
use DOMXPath;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class CredentialAccessTest extends TestCase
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

    public function testUserCanOpenAndEditConnectionsButCannotCreateOrDelete(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (glob(dirname(__DIR__, 2) . '/migrations/*.sql') ?: [] as $migration) {
            $pdo->exec((string) file_get_contents($migration));
        }
        $pdo->exec("INSERT INTO users (id, username, password_hash, role, created_at, updated_at) VALUES ('user', 'user', 'hash', 'user', 1, 1)");
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $openaiId = $credentials->create('gigachat', 'ИИ', [
            'provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1',
            'api_key' => 'saved-key', 'temperature' => 0.3, 'max_tokens' => 5000,
        ], 'original-model');
        $gigachatId = $credentials->create('gigachat', 'GigaChat', [
            'provider_type' => 'gigachat', 'api_url' => 'https://gigachat.example.test',
            'client_id' => 'id', 'client_secret' => 'secret',
        ], 'GigaChat');
        $telegramId = $credentials->create('telegram', 'Telegram', ['bot_token' => 'token']);
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), $audit, $session);
        $auth->login(['id' => 'user', 'username' => 'user', 'role' => 'user']);
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $twig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'user', 'role' => 'user']);
        $container = new Container();
        $container->set(GuestMiddleware::class, new GuestMiddleware($auth));
        $container->set(AuthMiddleware::class, new AuthMiddleware($auth, $session));
        $container->set(AdminMiddleware::class, new AdminMiddleware($auth));
        $container->set(CredentialController::class, new CredentialController($credentials, $audit, $auth, $session, $twig, new GigachatClient()));
        $app = AppFactory::createFromContainer($container);
        (require dirname(__DIR__, 2) . '/config/routes.php')($app, $container);
        $app->addRoutingMiddleware();
        $app->addErrorMiddleware(false, false, false);
        $requests = new ServerRequestFactory();

        $response = $app->handle($requests->createServerRequest('GET', '/credentials'));
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        foreach ([$openaiId, $gigachatId, $telegramId] as $id) {
            self::assertStringContainsString('href="/credentials/' . $id . '"', $html);
            self::assertSame(200, $app->handle($requests->createServerRequest('GET', '/credentials/' . $id))->getStatusCode());
        }
        self::assertStringNotContainsString('/credentials/create', $html);
        self::assertStringNotContainsString('/delete', $html);
        self::assertSame(403, $app->handle($requests->createServerRequest('GET', '/credentials/create'))->getStatusCode());
        self::assertSame(403, $app->handle($requests->createServerRequest('POST', '/credentials'))->getStatusCode());
        self::assertSame(403, $app->handle($requests->createServerRequest('POST', '/credentials/' . $openaiId . '/delete'))->getStatusCode());

        $html = (string) $app->handle($requests->createServerRequest('GET', '/credentials/' . $openaiId))->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        foreach (['provider_type', 'api_url', 'openai_api_url', 'api_key'] as $field) {
            self::assertCount(1, $xpath->query('//*[@name="' . $field . '" and @disabled]'));
        }
        self::assertCount(0, $xpath->query('//*[@name="openai_model" and @disabled]'));
        self::assertStringNotContainsString('saved-key', $html);
        self::assertStringNotContainsString('data-provider-preset', $html);

        $update = $requests->createServerRequest('POST', '/credentials/' . $openaiId)->withParsedBody([
            'name' => 'Новое имя', 'provider_type' => 'gigachat', 'api_url' => 'https://evil.test',
            'openai_api_url' => 'https://evil.test', 'api_key' => 'replacement',
            'openai_model' => 'new-model', 'temperature' => '0.5', 'max_tokens' => '6000',
        ]);
        self::assertSame(302, $app->handle($update)->getStatusCode());
        $saved = $credentials->find($openaiId);
        $payload = $credentials->payload($saved);
        self::assertSame('Новое имя', $saved['name']);
        self::assertSame('new-model', $saved['gigachat_model']);
        self::assertSame('openai', $payload['provider_type']);
        self::assertSame('https://example.test/v1', $payload['openai_api_url']);
        self::assertSame('saved-key', $payload['api_key']);
        self::assertArrayNotHasKey('api_url', $payload);
        self::assertEquals(0.5, $payload['temperature']);

        $update = $requests->createServerRequest('POST', '/credentials/' . $gigachatId)->withParsedBody([
            'name' => 'GigaChat', 'gigachat_model' => 'GigaChat-2', 'api_url' => 'https://evil.test',
        ]);
        self::assertSame(302, $app->handle($update)->getStatusCode());
        $payload = $credentials->payload($credentials->find($gigachatId));
        self::assertSame('https://gigachat.example.test', $payload['api_url']);

        $update = $requests->createServerRequest('POST', '/credentials/' . $telegramId)->withParsedBody([
            'name' => 'Telegram', 'bot_username' => 'example_bot',
        ]);
        self::assertSame(302, $app->handle($update)->getStatusCode());
        self::assertSame('example_bot', $credentials->payload($credentials->find($telegramId))['bot_username']);

        $auth->login(['id' => 'user', 'username' => 'admin', 'role' => 'admin']);
        $twig->getEnvironment()->addGlobal('current_user', ['id' => 'user', 'username' => 'admin', 'role' => 'admin']);
        $html = (string) $app->handle($requests->createServerRequest('GET', '/credentials'))->getBody();
        self::assertStringContainsString('/credentials/create', $html);
        self::assertStringContainsString('/credentials/' . $openaiId . '/delete', $html);
        $html = (string) $app->handle($requests->createServerRequest('GET', '/credentials/' . $openaiId))->getBody();
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new DOMXPath($document);
        foreach (['provider_type', 'api_url', 'openai_api_url', 'api_key'] as $field) {
            self::assertCount(0, $xpath->query('//*[@name="' . $field . '" and @disabled]'));
        }
    }
}
