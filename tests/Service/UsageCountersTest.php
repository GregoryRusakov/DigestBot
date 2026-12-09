<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service;

use DateTimeImmutable;
use DigestBot\Http\Controller\HomeController;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Repository\UsageRepository;
use DigestBot\Security\Auth;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Gigachat\GigachatException;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Service\Telegram\TelegramException;
use DigestBot\Support\Session;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Views\Twig;

final class UsageCountersTest extends TestCase
{
    public function testCountsModelRequestsIncludingErrorsButNotOauthFailures(): void
    {
        $pdo = $this->database();
        $usage = new UsageRepository($pdo);
        $http = $this->http([
            $this->json(200, ['access_token' => 'token']),
            $this->json(200, ['choices' => [['message' => ['content' => 'ok']]]]),
            $this->json(200, ['access_token' => 'token']),
            $this->json(503, ['message' => 'unavailable']),
            $this->json(401, ['message' => 'invalid credentials']),
        ]);
        $client = new GigachatClient(null, $http, null, $usage);
        $credentials = ['client_id' => 'id', 'client_secret' => 'secret', 'auth_url' => 'https://auth.example', 'api_url' => 'https://api.example'];

        $client->ask($credentials, 'первый запрос');
        for ($i = 0; $i < 2; $i++) {
            try {
                $client->ask($credentials, 'ошибка');
                self::fail('Ожидалась ошибка GigaChat.');
            } catch (GigachatException) {
                // Ошибка ответа модели учитывается, ошибка авторизации до запроса модели — нет.
            }
        }

        self::assertSame(['gigachat_request' => 2, 'telegram_message' => 0], $usage->countBetween(0, PHP_INT_MAX));
    }

    public function testCountsEachSuccessfulTelegramMessageEvenWhenAnotherChatFails(): void
    {
        $pdo = $this->database();
        $usage = new UsageRepository($pdo);
        $http = $this->http([
            $this->json(200, ['ok' => true, 'result' => ['id' => 1]]),
            $this->json(200, ['ok' => true, 'result' => ['message_id' => 1]]),
            $this->json(400, ['ok' => false, 'description' => 'Bad Request: chat not found']),
            $this->json(200, ['ok' => true, 'result' => ['message_id' => 2]]),
            $this->json(200, ['ok' => true, 'result' => ['message_id' => 3]]),
            $this->json(200, ['ok' => true, 'result' => ['message_id' => 4]]),
        ]);
        $client = (new TelegramClient('https://telegram.example', $http, null, null, $usage))
            ->forBot(['telegram_proxy_enabled' => 1, 'telegram_proxy_host' => '127.0.0.1', 'telegram_proxy_port' => 8080]);

        $client->getMe('token');
        try {
            $client->sendToChats('1,2', static function (string $chat) use ($client): void {
                $client->sendMessage('token', $chat, 'текст');
            });
            self::fail('Ожидалась ошибка второго чата.');
        } catch (TelegramException) {
        }
        $client->sendDocument('token', '1', 'answer.txt', 'текст');
        $client->sendToChats('3,4', static function (string $chat) use ($client): void {
            $client->sendMessage('token', $chat, 'текст');
        });

        self::assertSame(['gigachat_request' => 0, 'telegram_message' => 4], $usage->countBetween(0, PHP_INT_MAX));
    }

    public function testOverviewShowsOnlyTodayUsageEvents(): void
    {
        $pdo = $this->database();
        $pdo->exec('CREATE TABLE bots (id TEXT, enabled INTEGER, deleted_at INTEGER, schedule_mode TEXT)');
        $pdo->exec('CREATE TABLE credentials (id TEXT, type TEXT)');
        $today = new DateTimeImmutable('today');
        $insert = $pdo->prepare('INSERT INTO usage_events (type, created_at) VALUES (?, ?)');
        $insert->execute(['gigachat_request', $today->getTimestamp() * 1000]);
        $insert->execute(['gigachat_request', (int) (microtime(true) * 1000)]);
        $insert->execute(['telegram_message', (int) (microtime(true) * 1000)]);
        $insert->execute(['telegram_message', (int) (microtime(true) * 1000)]);
        $insert->execute(['telegram_message', (int) (microtime(true) * 1000)]);
        $insert->execute(['gigachat_request', $today->getTimestamp() * 1000 - 1]);
        $insert->execute(['telegram_message', $today->modify('+1 day')->getTimestamp() * 1000]);

        $session = new Session(['path' => '/tmp', 'lifetime' => 3600], ['url' => 'http://localhost']);
        $auth = new Auth(new UserRepository($pdo), new AuditRepository($pdo), $session);
        $previousSession = $_SESSION ?? [];
        $auth->login(['id' => 'admin', 'role' => 'admin']);
        $_SESSION = $previousSession;
        $controller = new HomeController($pdo, Twig::create(dirname(__DIR__, 2) . '/templates'), $auth);
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('GET', '/');
        $html = (string) $controller($request, new \Slim\Psr7\Response())->getBody();

        self::assertMatchesRegularExpression('/Провайдер ИИ за сутки\s*<\/span>\s*<strong class="card-value">2<\/strong>/u', $html);
        self::assertMatchesRegularExpression('/Telegram за сутки\s*<\/span>\s*<strong class="card-value">3<\/strong>/u', $html);
    }

    private function database(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/0008_usage_events.sql'));
        return $pdo;
    }

    /** @param list<Response> $responses */
    private function http(array $responses): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
