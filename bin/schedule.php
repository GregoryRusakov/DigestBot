<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use DigestBot\Repository\AuditRepository;
use DigestBot\Service\Schedule\ScheduledBotRunner;
use DigestBot\Service\Schedule\Scheduler;
use Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
if (is_file($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

$pdo = null;
try {
    $builder = new ContainerBuilder();
    $builder->useAutowiring(true);
    $builder->addDefinitions($root . '/config/container.php');
    $container = $builder->build();
    $settings = $container->get('settings');
    $pdo = $container->get(PDO::class);
    $scheduler = new Scheduler($pdo, $settings['paths']['locks']);
    $runner = $container->get(ScheduledBotRunner::class);
    $count = $scheduler->tick(new DateTimeImmutable('now'), $runner->run(...));
    fwrite(STDOUT, sprintf("Запусков по расписанию: %d\n", $count));
} catch (Throwable $e) {
    if ($pdo instanceof PDO) {
        try {
            (new AuditRepository($pdo))->log(null, 'run.failed', 'system', null, ['error' => $e->getMessage()]);
        } catch (Throwable $loggingError) {
            fwrite(STDERR, sprintf("Не удалось записать ошибку в журнал: %s\n", $loggingError->getMessage()));
        }
    }
    fwrite(STDERR, sprintf("Ошибка проверки расписания: %s\n", $e->getMessage()));
    exit(1);
}
