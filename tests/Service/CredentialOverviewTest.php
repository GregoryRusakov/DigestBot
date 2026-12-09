<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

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

final class CredentialOverviewTest extends TestCase
{
    public function testListsBothSectionsWithModelsAndUsernamesWithoutSecrets(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE credentials (id TEXT, type TEXT, name TEXT, payload_enc BLOB, created_at INTEGER, updated_at INTEGER, gigachat_model TEXT)');
        $credentials = new CredentialRepository($pdo, new Crypto(str_repeat('a', 32)));
        $credentials->create('gigachat', 'ИИ подключение', ['client_secret' => 'PRIVATE_AI_SECRET'], 'GigaChat-2-Pro');
        $credentials->create('telegram', 'Телеграм бот', ['bot_token' => 'PRIVATE_TG_TOKEN', 'bot_username' => 'example_bot']);
        $credentials->create('telegram', 'Бот с символом', ['bot_token' => 'TOKEN_TWO', 'bot_username' => '@other_bot']);
        $credentials->create('telegram', 'Без имени', ['bot_token' => 'ANOTHER_PRIVATE_TOKEN']);
        $pdo->exec("INSERT INTO credentials VALUES ('bad', 'telegram', 'Повреждённое', 'not-encrypted', 1, 1, NULL)");
        $audit = new AuditRepository($pdo);
        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $twig = Twig::create(dirname(__DIR__, 2) . '/templates');
        $controller = new CredentialController(
            $credentials, $audit, new Auth(new UserRepository($pdo), $audit, $session),
            $session, $twig, new GigachatClient(),
        );
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/credentials');
        $html = (string) $controller->index($request, (new ResponseFactory())->createResponse())->getBody();

        self::assertStringContainsString('<section id="gigachat"', $html);
        self::assertStringContainsString('<section id="telegram"', $html);
        self::assertLessThan(strpos($html, '<section id="telegram"'), strpos($html, '<section id="gigachat"'));
        self::assertStringContainsString('GigaChat-2-Pro', $html);
        self::assertStringContainsString('>example_bot</td>', $html);
        self::assertStringNotContainsString('@example_bot', $html);
        self::assertStringContainsString('>@other_bot</td>', $html);
        self::assertStringContainsString('Без имени', $html);
        self::assertStringContainsString('Повреждённое', $html);
        self::assertStringNotContainsString('PRIVATE_AI_SECRET', $html);
        self::assertStringNotContainsString('PRIVATE_TG_TOKEN', $html);
        self::assertStringNotContainsString('not-encrypted', $html);
        self::assertStringNotContainsString('data-tab="gigachat"', $html);
    }
}
