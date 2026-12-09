<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Telegram;

use DigestBot\Http\Controller\CredentialController;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\CredentialRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Security\Crypto;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Support\Session;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;

final class TelegramCredentialTest extends TestCase
{
    public function testUsernameIsSavedSeparatelyAndTokenIsKept(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('CREATE TABLE credentials (id TEXT, type TEXT, name TEXT, payload_enc BLOB, created_at INTEGER, updated_at INTEGER)');
        $pdo->exec('CREATE TABLE audit_log (id TEXT, user_id TEXT, action TEXT, entity TEXT, entity_id TEXT, payload TEXT, ip TEXT, created_at INTEGER)');
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), $audit, $session);
        $twig = Twig::create(dirname(__DIR__, 3) . '/templates');
        $controller = new CredentialController($credentials, $audit, $auth, $session, $twig, new GigachatClient());
        $requests = new ServerRequestFactory();
        $responses = new ResponseFactory();

        $request = $requests->createServerRequest('POST', '/credentials')->withParsedBody([
            'type' => 'telegram', 'name' => 'Рабочее подключение', 'bot_token' => 'secret', 'bot_username' => '@AnaliticaDigestBot',
        ]);
        self::assertSame(302, $controller->store($request, $responses->createResponse())->getStatusCode());
        $credential = $credentials->all('telegram')[0];
        self::assertSame('@AnaliticaDigestBot', $credentials->payload($credential)['bot_username']);
        self::assertSame('Рабочее подключение', $credentials->options('telegram')[0]['name']);
        self::assertSame('@AnaliticaDigestBot', $credentials->options('telegram')[0]['bot_username']);
        self::assertArrayNotHasKey('bot_token', $credentials->options('telegram')[0]);

        $update = $requests->createServerRequest('POST', '/credentials/' . $credential['id'])->withParsedBody([
            'name' => 'Рабочее подключение', 'bot_username' => '@AnotherDigestBot', 'bot_token' => '',
        ]);
        self::assertSame(302, $controller->update($update, $responses->createResponse(), ['id' => $credential['id']])->getStatusCode());
        $updated = $credentials->payload($credentials->find($credential['id']));
        self::assertSame('secret', $updated['bot_token']);
        self::assertSame('@AnotherDigestBot', $updated['bot_username']);
    }
}
