<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Telegram;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Service\Telegram\TelegramException;

final class TelegramClientTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    /**
     * @param list<Response> $responses
     */
    private function client(array $responses): TelegramClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new TelegramClient('https://api.telegram.org', new Client(['handler' => $stack]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    public function testSendMessagePassesChatIdAndParseMode(): void
    {
        $client = $this->client([
            self::json(200, ['ok' => true, 'result' => ['message_id' => 42]]),
        ]);

        $result = $client->sendMessage('123:AA', '-100500', 'привет', 'HTML', 7);

        self::assertSame(42, $result['message_id']);

        $request = $this->history[0]['request'];
        self::assertSame('https://api.telegram.org/bot123:AA/sendMessage', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true);
        self::assertSame('-100500', $payload['chat_id']);
        self::assertSame('привет', $payload['text']);
        self::assertSame('HTML', $payload['parse_mode']);
        self::assertSame(7, $payload['message_thread_id']);
    }

    public function testGetMeReturnsBot(): void
    {
        $client = $this->client([
            self::json(200, ['ok' => true, 'result' => ['id' => 1, 'username' => 'digest_bot']]),
        ]);

        self::assertSame('digest_bot', $client->getMe('123:AA')['username']);
    }

    public function testUnauthorizedTokenIsExplained(): void
    {
        $client = $this->client([
            self::json(401, ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized']),
        ]);

        $this->expectException(TelegramException::class);
        $this->expectExceptionMessageMatches('/Токен бота неверен/');

        $client->getMe('bad:token');
    }

    public function testChatNotFoundIsExplained(): void
    {
        $client = $this->client([
            self::json(400, ['ok' => false, 'description' => 'Bad Request: chat not found']),
        ]);

        $this->expectException(TelegramException::class);
        $this->expectExceptionMessageMatches('/Чат не найден/');

        $client->sendMessage('123:AA', '999', 'привет');
    }

    public function testEmptyTokenIsRejectedWithoutHttpCall(): void
    {
        $client = $this->client([]);

        $this->expectException(TelegramException::class);
        $this->expectExceptionMessageMatches('/нет токена/');

        $client->getMe('  ');
    }

    public function testEmptyChatIdIsRejected(): void
    {
        $client = $this->client([]);

        $this->expectException(TelegramException::class);
        $this->expectExceptionMessageMatches('/chat_id/');

        $client->sendMessage('123:AA', '', 'привет');
    }

    public function testRecentChatsAreUniqueAndSkipForeignUpdates(): void
    {
        $client = $this->client([
            self::json(200, ['ok' => true, 'result' => [
                ['message' => ['chat' => ['id' => 10, 'first_name' => 'Иван', 'type' => 'private']]],
                ['message' => ['chat' => ['id' => 10, 'first_name' => 'Иван', 'type' => 'private']]],
                ['message' => ['chat' => ['id' => -100, 'title' => 'Отдел', 'type' => 'supergroup']]],
                ['edited_message' => ['chat' => ['id' => 11]]],
            ]]),
        ]);

        $chats = $client->recentChats('123:AA');

        self::assertCount(2, $chats);
        self::assertSame('10', $chats[0]['id']);
        self::assertSame('Иван', $chats[0]['title']);
        self::assertSame('-100', $chats[1]['id']);
        self::assertSame('Отдел', $chats[1]['title']);
    }

    public function testSendDocumentUsesMultipartWithFilename(): void
    {
        $client = $this->client([
            self::json(200, ['ok' => true, 'result' => ['message_id' => 9]]),
        ]);

        $client->sendDocument('123:AA', '77', 'answer.txt', 'текст ответа');

        $request = $this->history[0]['request'];
        self::assertSame('https://api.telegram.org/bot123:AA/sendDocument', (string) $request->getUri());

        $body = (string) $request->getBody();
        self::assertStringContainsString('name="chat_id"', $body);
        self::assertStringContainsString('filename="answer.txt"', $body);
        self::assertStringContainsString('текст ответа', $body);
    }
}
