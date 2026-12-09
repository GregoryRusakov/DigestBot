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

$username = (string) $config['admin']['user'];
$password = (string) $config['admin']['password'];

if ($username === '' || $password === '') {
    fwrite(STDERR, "Задайте ADMIN_USER и ADMIN_PASSWORD в .env\n");
    exit(1);
}

if ($pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
    fwrite(STDOUT, "Пользователи уже есть — первичный администратор не создаётся.\n");
    exit(0);
}

$id = AdminSeeder::ensure($pdo, $username, $password);

if ($id === null) {
    fwrite(STDERR, "Не удалось создать администратора.\n");
    exit(1);
}

fwrite(STDOUT, sprintf("Создан администратор %s (id %s)\n", $username, $id));
