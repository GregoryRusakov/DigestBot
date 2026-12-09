<?php

declare(strict_types=1);

namespace DigestBot\Service\Telegram;

/** Преобразует выделения обычного Markdown в сущности Telegram. */
final class TelegramMarkdown
{
    /** @return list<array{text: string, entities: list<array{type: string, offset: int, length: int}>}> */
    public function messages(string $markdown): array
    {
        $text = '';
        $entities = [];
        $this->parse($markdown, $text, $entities);

        $messages = [];
        $chunk = '';
        $chunkLength = 0;
        $offset = 0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $length = self::utf16Length($character);
            if ($chunkLength + $length > 4096) {
                $messages[] = $this->message($chunk, $entities, $offset, $chunkLength);
                $offset += $chunkLength;
                $chunk = '';
                $chunkLength = 0;
            }
            $chunk .= $character;
            $chunkLength += $length;
        }
        if ($chunk !== '') {
            $messages[] = $this->message($chunk, $entities, $offset, $chunkLength);
        }

        return $messages;
    }

    /** @param list<array{type: string, offset: int, length: int}> $entities */
    private function parse(string $markdown, string &$text, array &$entities): void
    {
        $pattern = '~\\\\([\\\\`*_])|(`{1,3})(.*?)\g{2}|(\*\*|__)(?=\S)(.*?\S)\g{4}|(?<![\pL\pN_])(\*|_)(?![\s*_])(.+?\S|\S)\g{6}(?![\pL\pN_])~su';
        $position = 0;
        while (preg_match($pattern, $markdown, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $position) === 1) {
            $start = $match[0][1];
            $text .= substr($markdown, $position, $start - $position);
            if ($match[1][0] !== null) {
                $text .= $match[1][0];
            } elseif ($match[2][0] !== null) {
                $text .= $match[0][0];
            } else {
                $bold = $match[4][0] !== null;
                $entityOffset = self::utf16Length($text);
                $this->parse($match[$bold ? 5 : 7][0], $text, $entities);
                $entityLength = self::utf16Length($text) - $entityOffset;
                if ($entityLength > 0) {
                    $entities[] = ['type' => $bold ? 'bold' : 'italic', 'offset' => $entityOffset, 'length' => $entityLength];
                }
            }
            $position = $start + strlen($match[0][0]);
        }
        $text .= substr($markdown, $position);
    }

    /**
     * @param list<array{type: string, offset: int, length: int}> $entities
     * @return array{text: string, entities: list<array{type: string, offset: int, length: int}>}
     */
    private function message(string $text, array $entities, int $offset, int $length): array
    {
        $clipped = [];
        foreach ($entities as $entity) {
            $start = max($offset, $entity['offset']);
            $end = min($offset + $length, $entity['offset'] + $entity['length']);
            if ($end > $start) {
                $clipped[] = ['type' => $entity['type'], 'offset' => $start - $offset, 'length' => $end - $start];
            }
        }

        return ['text' => $text, 'entities' => $clipped];
    }

    private static function utf16Length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}
