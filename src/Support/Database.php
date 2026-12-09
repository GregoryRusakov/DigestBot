<?php

declare(strict_types=1);

namespace DigestBot\Support;

use PDO;

/**
 * Подключение к SQLite с настройками, обязательными по ТЗ (WAL, busy_timeout, FK).
 */
final class Database
{
    /**
     * @param array{path: string, busy_timeout: int} $config
     */
    public static function connect(array $config): PDO
    {
        $directory = dirname($config['path']);

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Не удалось создать каталог БД: %s', $directory));
        }

        $pdo = new PDO('sqlite:' . $config['path'], null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = ' . (int) $config['busy_timeout']);

        return $pdo;
    }
}
