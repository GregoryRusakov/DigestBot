<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Telegram;

use DigestBot\Service\Telegram\TelegramMarkdown;
use PHPUnit\Framework\TestCase;

final class TelegramMarkdownTest extends TestCase
{
    public function testConvertsBoldAndItalicAndCountsEmojiInUtf16(): void
    {
        $messages = (new TelegramMarkdown())->messages('😀 **жирный** и __важно__, *курсив* и _ещё_.');

        self::assertSame('😀 жирный и важно, курсив и ещё.', $messages[0]['text']);
        self::assertSame([
            ['type' => 'bold', 'offset' => 3, 'length' => 6],
            ['type' => 'bold', 'offset' => 12, 'length' => 5],
            ['type' => 'italic', 'offset' => 19, 'length' => 6],
            ['type' => 'italic', 'offset' => 28, 'length' => 3],
        ], $messages[0]['entities']);
    }

    public function testPreservesLiteralMarkersInCodeAndWords(): void
    {
        $messages = (new TelegramMarkdown())->messages('`**код**` file_name и \\*текст\\*');
        self::assertSame('`**код**` file_name и *текст*', $messages[0]['text']);
        self::assertSame([], $messages[0]['entities']);
    }

    public function testSplitsLongBoldTextWithoutBreakingItsFormatting(): void
    {
        $messages = (new TelegramMarkdown())->messages('**' . str_repeat('а', 4095) . '😀конец**');
        self::assertCount(2, $messages);
        self::assertSame(str_repeat('а', 4095), $messages[0]['text']);
        self::assertSame('😀конец', $messages[1]['text']);
        self::assertSame([['type' => 'bold', 'offset' => 0, 'length' => 4095]], $messages[0]['entities']);
        self::assertSame([['type' => 'bold', 'offset' => 0, 'length' => 7]], $messages[1]['entities']);
    }
}
