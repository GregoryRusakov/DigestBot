<?php

declare(strict_types=1);

use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\Views\Twig;
use DigestBot\Security\Crypto;
use DigestBot\Repository\UsageRepository;
use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Gigachat\GigachatClient;
use DigestBot\Service\Telegram\TelegramClient;
use DigestBot\Support\Database;
use DigestBot\Support\Session;

return [
    'settings' => require __DIR__ . '/settings.php',

    PDO::class => static function (ContainerInterface $c): PDO {
        return Database::connect($c->get('settings')['db']);
    },

    UsageRepository::class => static function (ContainerInterface $c): UsageRepository {
        return new UsageRepository($c->get(PDO::class), $c->get(LoggerInterface::class));
    },

    LoggerInterface::class => static function (ContainerInterface $c): LoggerInterface {
        $settings = $c->get('settings');
        $directory = $settings['paths']['logs'];

        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Не удалось создать каталог логов: %s', $directory));
        }

        $level = match (strtolower((string) $settings['log']['level'])) {
            'debug' => Level::Debug,
            'warning', 'warn' => Level::Warning,
            'error' => Level::Error,
            'critical' => Level::Critical,
            default => Level::Info,
        };

        $logger = new Logger('digestbot');
        $logger->pushHandler(new StreamHandler($directory . '/app.log', $level));

        return $logger;
    },

    Twig::class => static function (ContainerInterface $c): Twig {
        $settings = $c->get('settings');

        return Twig::create($settings['paths']['templates'], [
            'cache' => false,
            'debug' => $settings['app']['debug'],
        ]);
    },

    Session::class => static function (ContainerInterface $c): Session {
        $settings = $c->get('settings');

        return new Session(
            [
                'path' => $settings['paths']['sessions'],
                'lifetime' => $settings['security']['session_lifetime'],
            ],
            ['url' => $settings['app']['url']],
        );
    },

    Crypto::class => static function (ContainerInterface $c): Crypto {        $settings = $c->get('settings');
        $encoded = (string) $settings['security']['app_key'];

        if ($encoded !== '') {
            $key = base64_decode($encoded, true);

            if ($key === false || strlen($key) !== 32) {
                throw new RuntimeException('APP_KEY должен быть base64-строкой от 32 байт.');
            }

            return new Crypto($key);
        }

        $file = $settings['paths']['data'] . '/app.key';

        if (!is_file($file)) {
            $directory = dirname($file);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new RuntimeException(sprintf('Не удалось создать каталог для ключа: %s', $directory));
            }

            file_put_contents($file, base64_encode(random_bytes(32)));
            @chmod($file, 0600);
        }

        $key = base64_decode(trim((string) file_get_contents($file)), true);

        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('Файл ключа повреждён: ' . $file);
        }

        return new Crypto($key);
    },

    CatalogScanner::class => static function (ContainerInterface $c): CatalogScanner {
        return new CatalogScanner($c->get('settings')['catalog']['allowed_roots'], $c->get('settings')['paths']['root']);
    },

    TelegramClient::class => static function (ContainerInterface $c): TelegramClient {
        return new TelegramClient(
            (string) $c->get('settings')['telegram']['api_url'],
            null,
            $c->get(LoggerInterface::class),
            null,
            $c->get(UsageRepository::class),
        );
    },

    GigachatClient::class => static function (ContainerInterface $c): GigachatClient {
        return new GigachatClient(
            (string) $c->get('settings')['gigachat']['ca_bundle'],
            null,
            $c->get(LoggerInterface::class),
            $c->get(UsageRepository::class),
        );
    },
];
