<?php

declare(strict_types=1);

use DI\ContainerBuilder;
use Dotenv\Dotenv;
use Psr\Log\LoggerInterface;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;
use DigestBot\Http\Middleware\CsrfMiddleware;
use DigestBot\Http\Middleware\SessionMiddleware;
use DigestBot\Http\Middleware\TrailingSlashMiddleware;
use DigestBot\Http\Middleware\WebContextMiddleware;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);

if (is_file($root . '/.env')) {
    Dotenv::createImmutable($root)->safeLoad();
}

$settings = require $root . '/config/settings.php';
date_default_timezone_set($settings['app']['timezone']);

error_reporting(E_ALL);
ini_set('display_errors', $settings['app']['debug'] ? '1' : '0');

$builder = new ContainerBuilder();
$builder->useAutowiring(true);
$builder->addDefinitions($root . '/config/container.php');
$container = $builder->build();

AppFactory::setContainer($container);
$app = AppFactory::create();

$app->addBodyParsingMiddleware();
$app->addRoutingMiddleware();
$app->add(new TrailingSlashMiddleware());

/** @var Twig $twig */
$twig = $container->get(Twig::class);
$twig->getEnvironment()->addGlobal('app_name', $settings['app']['name']);
$twig->getEnvironment()->addGlobal('app_version', $settings['app']['version']);

$session = $container->get(Session::class);

$app->add(new WebContextMiddleware($twig, $container->get(Auth::class), $session));
$app->add(new CsrfMiddleware($session));
$app->add(new SessionMiddleware($session));

$app->addErrorMiddleware(
    $settings['app']['debug'],
    true,
    true,
    $container->get(LoggerInterface::class)
);

(require $root . '/config/routes.php')($app, $container);

$app->run();
