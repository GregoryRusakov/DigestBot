<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Telegram;

use DigestBot\Service\Telegram\DigestSender;
use DigestBot\Service\Telegram\TelegramClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DigestSenderTest extends TestCase
{
    private array $history = [];

    private function sender(array $responses = []): DigestSender
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $telegram = new TelegramClient('https://api.telegram.org', new Client(['handler' => $stack]));

        return new DigestSender(dirname(__DIR__, 3), $telegram);
    }

    public function testEmptyDirectoryHasNothingToSend(): void
    {
        self::assertNull($this->sender()->latest('/tests/fixtures/empty-digests/'));
        self::assertCount(0, $this->history);
    }

    public function testLatestFileIsSelectedByModificationTime(): void
    {
        $directory = dirname(__DIR__, 2) . '/fixtures/digests/';
        $first = $directory . 'first.txt';
        $second = $directory . 'second.txt';
        $expected = filemtime($first) > filemtime($second) ? $first : $second;

        self::assertSame($expected, $this->sender()->latest('tests/fixtures/digests'));
    }

    public function testMissingDirectoryIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Каталог ответов недоступен');
        $this->sender()->latest('tests/fixtures/нет-такой-папки');
    }

    public function testShortDigestIsSentAsText(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42_7', 'auto', 'HTML');

        $request = $this->history[0]['request'];
        self::assertStringEndsWith('/sendMessage', (string) $request->getUri());
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame('42', $body['chat_id']);
        self::assertSame(file_get_contents($file), $body['text']);
        self::assertSame('HTML', $body['parse_mode']);
        self::assertSame(7, $body['message_thread_id']);
    }

    public function testDocumentModeSendsFile(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42', 'document', 'HTML');

        $request = $this->history[0]['request'];
        self::assertStringEndsWith('/sendDocument', (string) $request->getUri());
        self::assertStringContainsString('filename="first.txt"', (string) $request->getBody());
    }

    public function testTextIsSentToEachRecipientIncludingGroup(): void
    {
        $success = new Response(200, [], '{"ok":true,"result":{"message_id":1}}');
        $sender = $this->sender([$success, $success]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        $sender->send($file, '123:AA', '42, -100500', 'text', 'HTML');

        self::assertCount(2, $this->history);
        self::assertSame('42', json_decode((string) $this->history[0]['request']->getBody(), true)['chat_id']);
        self::assertSame('-100500', json_decode((string) $this->history[1]['request']->getBody(), true)['chat_id']);
    }

    public function testDocumentIsSentToEachRecipient(): void
    {
        $success = new Response(200, [], '{"ok":true,"result":{"message_id":1}}');
        $sender = $this->sender([$success, $success]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        $sender->send($file, '123:AA', '42, -100500', 'document', 'HTML');

        self::assertCount(2, $this->history);
        foreach (['42', '-100500'] as $index => $chatId) {
            $request = $this->history[$index]['request'];
            self::assertStringEndsWith('/sendDocument', (string) $request->getUri());
            self::assertStringContainsString("\r\n\r\n" . $chatId . "\r\n", (string) $request->getBody());
        }
    }

    public function testEachTextRecipientUsesItsOwnTopic(): void
    {
        $success = new Response(200, [], '{"ok":true,"result":{"message_id":1}}');
        $sender = $this->sender([$success, $success, $success]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        $sender->send($file, '123:AA', '-100500_7, -100600_8, 42', 'text', 'HTML');

        $first = json_decode((string) $this->history[0]['request']->getBody(), true);
        $second = json_decode((string) $this->history[1]['request']->getBody(), true);
        $third = json_decode((string) $this->history[2]['request']->getBody(), true);
        self::assertSame('-100500', $first['chat_id']);
        self::assertSame(7, $first['message_thread_id']);
        self::assertSame('-100600', $second['chat_id']);
        self::assertSame(8, $second['message_thread_id']);
        self::assertSame('42', $third['chat_id']);
        self::assertArrayNotHasKey('message_thread_id', $third);
    }

    public function testEachDocumentRecipientUsesItsOwnTopic(): void
    {
        $success = new Response(200, [], '{"ok":true,"result":{"message_id":1}}');
        $sender = $this->sender([$success, $success]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        $sender->send($file, '123:AA', '-100500_7, -100600_8', 'document', 'HTML');

        foreach ([['-100500', '7'], ['-100600', '8']] as $index => [$chatId, $threadId]) {
            $body = (string) $this->history[$index]['request']->getBody();
            self::assertStringContainsString("\r\n\r\n" . $chatId . "\r\n", $body);
            self::assertStringContainsString('name="message_thread_id"', $body);
            self::assertStringContainsString("\r\n\r\n" . $threadId . "\r\n", $body);
        }
    }

    public function testInvalidTopicIsRejectedBeforeSending(): void
    {
        $sender = $this->sender();
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        try {
            $sender->send($file, '123:AA', '42, -100500_wrong', 'text', 'HTML');
            self::fail('Ожидалась ошибка формата темы.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Неверный формат получателя: -100500_wrong', $e->getMessage());
            self::assertCount(0, $this->history);
        }
    }

    public function testFailureDoesNotPreventDeliveryToOtherRecipients(): void
    {
        $sender = $this->sender([
            new Response(400, [], '{"ok":false,"description":"Bad Request: chat not found"}'),
            new Response(200, [], '{"ok":true,"result":{"message_id":1}}'),
        ]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        try {
            $sender->send($file, '123:AA', '42, -100500', 'text', 'HTML');
            self::fail('Ожидалась ошибка отправки.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('42: Чат не найден', $e->getMessage());
            self::assertStringContainsString('Отправлено в чаты: -100500', $e->getMessage());
            self::assertCount(2, $this->history);
        }
    }

    public function testGroupTopicSucceedsWhenPersonalChatIsNotFound(): void
    {
        $sender = $this->sender([
            new Response(200, [], '{"ok":true,"result":{"message_id":1}}'),
            new Response(400, [], '{"ok":false,"description":"Bad Request: chat not found"}'),
        ]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        try {
            $sender->send($file, '123:AA', '-1003180902008_5228, 258094131', 'text', 'HTML');
            self::fail('Ожидалась ошибка личного чата.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Отправлено в чаты: -1003180902008_5228', $e->getMessage());
            self::assertStringContainsString('258094131: Чат не найден', $e->getMessage());
            self::assertStringContainsString('открыть именно этого бота', $e->getMessage());
            $group = json_decode((string) $this->history[0]['request']->getBody(), true);
            $personal = json_decode((string) $this->history[1]['request']->getBody(), true);
            self::assertSame('-1003180902008', $group['chat_id']);
            self::assertSame(5228, $group['message_thread_id']);
            self::assertSame('258094131', $personal['chat_id']);
            self::assertArrayNotHasKey('message_thread_id', $personal);
        }
    }

    public function testEmptyRecipientIsRejectedBeforeSending(): void
    {
        $sender = $this->sender();
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';

        try {
            $sender->send($file, '123:AA', '42, , -100500', 'text', 'HTML');
            self::fail('Ожидалась ошибка списка получателей.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('chat_id каждого получателя', $e->getMessage());
            self::assertCount(0, $this->history);
        }
    }

    public function testAdditionalTextSurroundsMessage(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42', 'text', 'HTML', 'Вступление', 'Подпись');

        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        self::assertSame("Вступление\n\nПервый тестовый дайджест.\n\nПодпись", $body['text']);
    }

    public function testOrdinaryMarkdownIsSentAsTelegramEntities(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42', 'text', 'MarkdownText', '**Важно**');

        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        self::assertStringStartsWith("Важно\n\n", $body['text']);
        self::assertSame([['type' => 'bold', 'offset' => 0, 'length' => 5]], $body['entities']);
        self::assertArrayNotHasKey('parse_mode', $body);
    }

    public function testAdditionalTextIsIncludedInDocument(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42', 'document', 'HTML', 'Вступление', 'Подпись');

        $body = (string) $this->history[0]['request']->getBody();
        self::assertStringContainsString("Вступление\n\nПервый тестовый дайджест.\n\nПодпись", $body);
    }

    public function testAdditionalTextIsIncludedBeforeAutomaticModeSelection(): void
    {
        $sender = $this->sender([new Response(200, [], '{"ok":true,"result":{"message_id":1}}')]);
        $file = dirname(__DIR__, 2) . '/fixtures/digests/first.txt';
        $sender->send($file, '123:AA', '42', 'auto', 'HTML', str_repeat('а', 4096));

        self::assertStringEndsWith('/sendDocument', (string) $this->history[0]['request']->getUri());
    }
}
