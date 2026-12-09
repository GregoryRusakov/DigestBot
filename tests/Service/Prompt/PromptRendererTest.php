<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Prompt;

use PHPUnit\Framework\TestCase;
use DigestBot\Service\Prompt\PromptRenderer;

final class PromptRendererTest extends TestCase
{
    public function testPromptIsClampedToCharLimit(): void
    {
        $bot = [
            'name' => 'Тест',
            'timezone' => 'UTC',
            'system_prompt' => 'СИС',
            'prompt_template' => str_repeat('а', 100),
        ];

        $result = (new PromptRenderer())->render($bot, [], null, 50);

        self::assertSame(50, $result['chars']);
        self::assertSame('СИС', $result['system']);
        self::assertSame(47, mb_strlen($result['user']));
        self::assertSame(50, mb_strlen($result['messages'][0]['content']) + mb_strlen($result['messages'][1]['content']));
    }

    public function testSystemPromptSurvivesLongerThanUserPart(): void
    {
        $bot = [
            'name' => 'Тест',
            'timezone' => 'UTC',
            'system_prompt' => str_repeat('с', 10),
            'prompt_template' => str_repeat('п', 100),
        ];

        $result = (new PromptRenderer())->render($bot, [], null, 40);

        self::assertSame(10, mb_strlen($result['system']));
        self::assertSame(30, mb_strlen($result['user']));
        self::assertSame(40, $result['chars']);
    }

    public function testContentIsKeptWhenLimitIsBigger(): void
    {
        $bot = [
            'name' => 'Тест',
            'timezone' => 'UTC',
            'system_prompt' => 'СИС',
            'prompt_template' => 'короткий промпт',
        ];

        $result = (new PromptRenderer())->render($bot, [], null, 1000);

        self::assertSame('короткий промпт', $result['user']);
    }

    public function testWithoutLimitNothingIsCut(): void
    {
        $text = str_repeat('я', 500);
        $bot = [
            'name' => 'Тест',
            'timezone' => 'UTC',
            'system_prompt' => '',
            'prompt_template' => $text,
        ];

        $result = (new PromptRenderer())->render($bot, []);

        self::assertSame(500, $result['chars']);
    }

    public function testTinyLimitCutsSystemToo(): void
    {
        $bot = [
            'name' => 'Тест',
            'timezone' => 'UTC',
            'system_prompt' => str_repeat('с', 100),
            'prompt_template' => str_repeat('п', 100),
        ];

        $result = (new PromptRenderer())->render($bot, [], null, 20);

        self::assertSame(20, $result['chars']);
        self::assertSame(20, mb_strlen($result['system']));
        self::assertSame('', $result['user']);
    }
}
