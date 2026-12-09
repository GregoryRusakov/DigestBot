<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Gigachat;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Gigachat\GigachatException;

final class GigachatClientTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    /**
     * @param list<Response> $responses
     */
    private function client(array $responses): GigachatClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new GigachatClient(null, new Client(['handler' => $stack]));
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * @return array<string, string>
     */
    private static function credential(): array
    {
        return [
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'scope' => 'GIGACHAT_API_PERS',
            'auth_url' => 'https://ngw.example/api/v2/oauth',
            'api_url' => 'https://api.example/v1',
        ];
    }

    public function testAskGetsTokenAndReturnsAnswer(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN', 'expires_at' => 0]),
            self::json(200, [
                'model' => 'GigaChat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'работает']]],
                'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 3],
            ]),
        ]);

        $result = $client->ask(self::credential(), 'проверка', 'GigaChat');

        self::assertSame('работает', $result['answer']);
        self::assertSame('GigaChat', $result['model']);
        self::assertSame(15, $result['prompt_tokens'] + $result['completion_tokens']);

        $authRequest = $this->history[0]['request'];
        self::assertSame('https://ngw.example/api/v2/oauth', (string) $authRequest->getUri());
        self::assertSame('Basic ' . base64_encode('client-id:client-secret'), $authRequest->getHeaderLine('Authorization'));
        parse_str((string) $authRequest->getBody(), $authBody);
        self::assertSame('client_credentials', $authBody['grant_type']);
        self::assertSame('GIGACHAT_API_PERS', $authBody['scope']);

        $chatRequest = $this->history[1]['request'];
        self::assertSame('https://api.example/v1/chat/completions', (string) $chatRequest->getUri());
        self::assertSame('Bearer TOKEN', $chatRequest->getHeaderLine('Authorization'));

        $chatBody = json_decode((string) $chatRequest->getBody(), true);
        self::assertSame('GigaChat', $chatBody['model']);
        self::assertSame('проверка', $chatBody['messages'][0]['content']);
    }

    public function testAnswerLimitCountsCharactersAndPreservesTokenLimit(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(200, ['choices' => [['message' => ['content' => 'Привет, мир']]]]),
        ]);

        $result = $client->chat(self::credential(), [['role' => 'user', 'content' => 'тест']], 'GigaChat', 80, 0.3, 6);

        self::assertSame('Привет', $result['answer']);
        self::assertTrue($result['truncated']);
        $body = json_decode((string) $this->history[1]['request']->getBody(), true);
        self::assertSame(80, $body['max_tokens']);
    }

    public function testAnswerWithoutCharacterLimitIsUnchanged(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(200, ['choices' => [['message' => ['content' => 'Привет, мир']]]]),
        ]);

        $result = $client->chat(self::credential(), [['role' => 'user', 'content' => 'тест']]);

        self::assertSame('Привет, мир', $result['answer']);
        self::assertFalse($result['truncated']);
    }

    public function testRejectedKeysAreExplained(): void
    {
        $client = $this->client([
            self::json(401, ['message' => 'Invalid credentials']),
        ]);

        $this->expectException(GigachatException::class);
        $this->expectExceptionMessageMatches('/Ключи провайдера ИИ не приняты/');

        $client->ask(self::credential(), 'проверка');
    }

    public function testMissingSecretIsRejectedWithoutHttpCall(): void
    {
        $client = $this->client([]);
        $credential = self::credential();
        $credential['client_secret'] = '';

        $this->expectException(GigachatException::class);
        $this->expectExceptionMessageMatches('/client_id или client_secret/');

        $client->ask($credential, 'проверка');
    }

    public function testExpiredTokenIsExplained(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(401, ['message' => 'Token expired']),
        ]);

        $this->expectException(GigachatException::class);
        $this->expectExceptionMessageMatches('/Токен провайдера ИИ отклонён/');

        $client->ask(self::credential(), 'проверка');
    }

    public function testServerErrorIsExplained(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(503, ['message' => 'Service Unavailable']),
        ]);

        $this->expectException(GigachatException::class);
        $this->expectExceptionMessageMatches('/недоступен/');

        $client->ask(self::credential(), 'проверка');
    }

    public function testCombinedBase64CredentialIsSentAsIs(): void
    {
        $combined = base64_encode('client-id:client-secret');

        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(200, [
                'model' => 'GigaChat',
                'choices' => [['message' => ['content' => 'ok']]],
            ]),
        ]);

        $credential = self::credential();
        $credential['client_id'] = $combined;
        $credential['client_secret'] = '';

        $client->ask($credential, 'проверка');

        self::assertSame('Basic ' . $combined, $this->history[0]['request']->getHeaderLine('Authorization'));
    }

    public function testEmptyAnswerIsReported(): void
    {
        $client = $this->client([
            self::json(200, ['access_token' => 'TOKEN']),
            self::json(200, ['choices' => [['message' => ['content' => '  ']]]]),
        ]);

        $this->expectException(GigachatException::class);
        $this->expectExceptionMessageMatches('/без текста/');

        $client->ask(self::credential(), 'проверка');
    }
}
