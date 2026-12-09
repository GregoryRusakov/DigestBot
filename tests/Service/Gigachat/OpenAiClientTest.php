<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Gigachat;

use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Gigachat\GigachatException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class OpenAiClientTest extends TestCase
{
    public function testLegacyAddressesAndExplicitAddresses(): void
    {
        $history = [];
        $response = '{"choices":[{"message":{"content":"ответ"}}]}';
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], $response),
            new Response(200, [], $response),
            new Response(200, [], $response),
        ]));
        $stack->push(Middleware::history($history));
        $client = new GigachatClient(null, new Client(['handler' => $stack]));
        $base = ['provider_type' => 'openai', 'api_key' => 'key'];
        $messages = [['role' => 'user', 'content' => 'тест']];
        $client->chat($base + ['openai_api_url' => 'https://example.test/v1'], $messages, 'model');
        $client->chat($base + ['openai_api_url' => 'https://example.test/chat/completions'], $messages, 'model');
        $client->chat($base + ['openai_api_url' => 'https://example.test/custom/?version=1', 'openai_full_url' => true], $messages, 'model');
        self::assertSame('https://example.test/v1/chat/completions', (string) $history[0]['request']->getUri());
        self::assertSame('https://example.test/chat/completions', (string) $history[1]['request']->getUri());
        self::assertSame('https://example.test/custom/?version=1', (string) $history[2]['request']->getUri());
    }

    public function testMissingUsageAndAnswerLimit(): void
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], '{"choices":[{"message":{"content":"Привет"}}]}'),
        ]))]);
        $answer = (new GigachatClient(null, $http))->chat(
            ['provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1', 'api_key' => 'key'],
            [['role' => 'user', 'content' => 'тест']], 'model', 20, 0.3, 3,
        );
        self::assertSame('При', $answer['answer']);
        self::assertTrue($answer['truncated']);
        self::assertSame(0, $answer['prompt_tokens']);
        self::assertSame(0, $answer['completion_tokens']);
        self::assertSame('model', $answer['model']);
    }

    public function testApiErrorDoesNotExposeServerResponse(): void
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(401, [], '{"error":{"message":"secret-key"}}'),
        ]))]);
        try {
            (new GigachatClient(null, $http))->chat(
                ['provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1', 'api_key' => 'secret-key'],
                [['role' => 'user', 'content' => 'тест']], 'model', 20, 0.3,
            );
            self::fail('Ожидалась ошибка API.');
        } catch (GigachatException $e) {
            self::assertSame(401, $e->httpStatus());
            self::assertStringNotContainsString('secret-key', $e->getMessage());
        }
    }

    public function testEmptyAnswerReportsSafeDiagnostics(): void
    {
        $body = json_encode([
            'choices' => [[
                'finish_reason' => 'length',
                'message' => ['content' => '', 'reasoning_content' => 'PRIVATE_REASONING'],
            ]],
            'usage' => [
                'prompt_tokens' => 12,
                'completion_tokens' => 80,
                'completion_tokens_details' => ['reasoning_tokens' => 80],
            ],
            'secret' => 'PRIVATE_KEY',
        ], JSON_THROW_ON_ERROR);
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)]))]);
        try {
            (new GigachatClient(null, $http))->chat(
                ['provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1', 'api_key' => 'PRIVATE_KEY'],
                [['role' => 'user', 'content' => 'PRIVATE_PROMPT']], 'model', 80, 0.3,
            );
            self::fail('Ожидалась ошибка пустого ответа.');
        } catch (GigachatException $e) {
            $diagnostic = $e->getMessage();
            self::assertStringContainsString('причина завершения: length', $diagnostic);
            self::assertStringContainsString('content: пустая строка', $diagnostic);
            self::assertStringContainsString('поле рассуждений: присутствует', $diagnostic);
            self::assertStringContainsString('токены рассуждений: 80', $diagnostic);
            self::assertStringNotContainsString('PRIVATE_REASONING', $diagnostic);
            self::assertStringNotContainsString('PRIVATE_KEY', $diagnostic);
            self::assertStringNotContainsString('PRIVATE_PROMPT', $diagnostic);
        }
    }

    public function testEmptyAnswerDoesNotExposeUnknownFinishReason(): void
    {
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], '{"choices":[{"finish_reason":"PRIVATE_VALUE","message":{"content":null}}]}'),
        ]))]);
        try {
            (new GigachatClient(null, $http))->chat(
                ['provider_type' => 'openai', 'openai_api_url' => 'https://example.test/v1', 'api_key' => 'key'],
                [['role' => 'user', 'content' => 'тест']], 'model', 80, 0.3,
            );
            self::fail('Ожидалась ошибка пустого ответа.');
        } catch (GigachatException $e) {
            self::assertStringContainsString('причина завершения: другая', $e->getMessage());
            self::assertStringContainsString('content: null', $e->getMessage());
            self::assertStringNotContainsString('PRIVATE_VALUE', $e->getMessage());
        }
    }
}
