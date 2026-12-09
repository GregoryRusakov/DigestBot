<?php

declare(strict_types=1);

use DigestBot\Support\AdminSeeder;
use DigestBot\Support\Database;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);

if (is_file($root . '/.env')) {
    Dotenv\Dotenv::createImmutable($root)->safeLoad();
}

$config = require $root . '/config/settings.php';
$pdo = Database::connect($config['db']);

$pdo->exec(
    'CREATE TABLE IF NOT EXISTS schema_migrations (
        filename   TEXT PRIMARY KEY,
        applied_at INTEGER NOT NULL
    )'
);

$applied = $pdo->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$files = glob($config['paths']['migrations'] . '/*.sql') ?: [];
sort($files);

$count = 0;

foreach ($files as $file) {
    $name = basename($file);

    if (in_array($name, $applied, true)) {
        continue;
    }

    $sql = file_get_contents($file);
    if ($sql === false || trim($sql) === '') {
        fwrite(STDERR, sprintf("Пустая миграция: %s\n", $name));
        exit(1);
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $statement = $pdo->prepare('INSERT INTO schema_migrations (filename, applied_at) VALUES (?, ?)');
        $statement->execute([$name, (int) (microtime(true) * 1000)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        fwrite(STDERR, sprintf("Ошибка миграции %s: %s\n", $name, $e->getMessage()));
        exit(1);
    }

    fwrite(STDOUT, sprintf("Применена миграция: %s\n", $name));
    $count++;
}

if ($count === 0) {
    fwrite(STDOUT, "Все миграции уже применены.\n");
} else {
    fwrite(STDOUT, sprintf("Готово. Применено миграций: %d\n", $count));
}

$adminId = AdminSeeder::ensure(
    $pdo,
    (string) $config['admin']['user'],
    (string) $config['admin']['password'],
);

if ($adminId !== null) {
    fwrite(STDOUT, sprintf("Создан первичный администратор: %s\n", $config['admin']['user']));
}

fwrite(STDOUT, sprintf("Файл БД: %s\n", $config['db']['path']));
