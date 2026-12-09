<?php

declare(strict_types=1);

namespace DigestBot\Service\Gigachat;

use DateTimeImmutable;
use DateTimeZone;
use DigestBot\Support\ProjectPath;
use RuntimeException;
use Throwable;

/** Сохраняет ответ в существующую папку проекта, не перезаписывая файлы. */
final class AnswerWriter
{
    public function __construct(private readonly string $projectRoot)
    {
    }

    public function save(string $directory, string $answer, string $timezone): string
    {
        $path = ProjectPath::resolve($directory, $this->projectRoot);
        if ($path === null) {
            throw new RuntimeException('Каталог ответов не найден. Укажите существующую папку относительно папки проекта.');
        }

        try {
            $zone = new DateTimeZone($timezone);
        } catch (Throwable) {
            $zone = new DateTimeZone('UTC');
        }

        $filename = (new DateTimeImmutable('now', $zone))->format('Ymd-H-i-s') . '-' . bin2hex(random_bytes(4)) . '-answer.txt';
        $handle = @fopen($path . DIRECTORY_SEPARATOR . $filename, 'x');
        if ($handle === false) {
            throw new RuntimeException('Не удалось создать файл ответа. Проверьте права на запись в каталог.');
        }

        try {
            $written = fwrite($handle, $answer);
            if ($written === false || $written !== strlen($answer)) {
                throw new RuntimeException('Не удалось полностью сохранить ответ в файл.');
            }
        } finally {
            fclose($handle);
        }

        return rtrim(str_replace('\\', '/', $directory), '/') . '/' . $filename;
    }
}
