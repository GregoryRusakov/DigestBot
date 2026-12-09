<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Slim\App;
use DigestBot\Http\Controller\AuditController;
use DigestBot\Http\Controller\AuthController;
use DigestBot\Http\Controller\BotController;
use DigestBot\Http\Controller\CredentialController;
use DigestBot\Http\Controller\HealthController;
use DigestBot\Http\Controller\HomeController;
use DigestBot\Http\Controller\UserController;
use DigestBot\Http\Middleware\AdminMiddleware;
use DigestBot\Http\Middleware\AuthMiddleware;
use DigestBot\Http\Middleware\GuestMiddleware;

return static function (App $app, ContainerInterface $container): void {
    $guest = $container->get(GuestMiddleware::class);
    $auth = $container->get(AuthMiddleware::class);
    $admin = $container->get(AdminMiddleware::class);

    $app->get('/login', [AuthController::class, 'showLogin'])->add($guest);
    $app->post('/login', [AuthController::class, 'login'])->add($guest);
    $app->post('/logout', [AuthController::class, 'logout'])->add($auth);

    $app->get('/', HomeController::class)->add($auth);

    // Боты: просмотр доступен всем, изменение — только администратору.
    $app->get('/bots', [BotController::class, 'index'])->add($auth);
    $app->get('/bots/create', [BotController::class, 'create'])->add($admin)->add($auth);
    $app->post('/bots', [BotController::class, 'store'])->add($admin)->add($auth);
    $app->get('/bots/{id}', [BotController::class, 'show'])->add($auth);
    // Пользователь может менять промпт и текст до и после ответа в Telegram.
    $app->post('/bots/{id}', [BotController::class, 'update'])->add($auth);
    $app->post('/bots/{id}/toggle', [BotController::class, 'toggle'])->add($admin)->add($auth);
    $app->post('/bots/{id}/duplicate', [BotController::class, 'duplicate'])->add($admin)->add($auth);
    $app->post('/bots/{id}/delete', [BotController::class, 'destroy'])->add($admin)->add($auth);
    $app->post('/bots/{id}/check-catalog', [BotController::class, 'checkCatalog'])->add($admin)->add($auth);
    $app->post('/bots/{id}/preview-prompt', [BotController::class, 'previewPrompt'])->add($admin)->add($auth);
    $app->post('/bots/{id}/run', [BotController::class, 'run'])->add($auth);
    $app->post('/bots/{id}/check-telegram', [BotController::class, 'checkTelegram'])->add($auth);
    $app->post('/bots/{id}/send-digest', [BotController::class, 'sendDigest'])->add($auth);

    // Подключения GigaChat и Telegram — только администратор.
    $app->get('/credentials', [CredentialController::class, 'index'])->add($admin)->add($auth);
    $app->get('/credentials/create', [CredentialController::class, 'create'])->add($admin)->add($auth);
    $app->post('/credentials', [CredentialController::class, 'store'])->add($admin)->add($auth);
    $app->get('/credentials/{id}', [CredentialController::class, 'edit'])->add($admin)->add($auth);
    $app->post('/credentials/{id}', [CredentialController::class, 'update'])->add($admin)->add($auth);
    $app->post('/credentials/{id}/delete', [CredentialController::class, 'destroy'])->add($admin)->add($auth);
    $app->post('/credentials/{id}/test', [CredentialController::class, 'test'])->add($admin)->add($auth);

    // Пользователи — только администратор.
    $app->get('/users', [UserController::class, 'index'])->add($admin)->add($auth);
    $app->get('/users/create', [UserController::class, 'create'])->add($admin)->add($auth);
    $app->post('/users', [UserController::class, 'store'])->add($admin)->add($auth);
    $app->get('/users/{id}', [UserController::class, 'edit'])->add($admin)->add($auth);
    $app->post('/users/{id}', [UserController::class, 'update'])->add($admin)->add($auth);

    // Журнал действий — только администратор.
    $app->get('/journal', [AuditController::class, 'index'])->add($admin)->add($auth);
    $app->post('/journal/clear', [AuditController::class, 'clear'])->add($admin)->add($auth);
    $app->post('/bots/{id}/journal/clear', [AuditController::class, 'clear'])->add($admin)->add($auth);

    $app->get('/healthz', HealthController::class)->setName('health');
};
