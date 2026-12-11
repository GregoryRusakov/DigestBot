<?php

declare(strict_types=1);

use DigestBot\Support\Env;

$root = dirname(__DIR__);

return [
    'app' => [
        'name' => 'DigestBot',
        'version' => '0019',
        'env' => Env::get('APP_ENV', 'production'),
        'debug' => Env::bool('APP_DEBUG', false),
        'url' => Env::get('APP_URL', 'http://localhost:333'),
        'timezone' => Env::get('TZ', 'UTC'),
    ],

    'paths' => [
        'root' => $root,
        'templates' => $root . '/templates',
        'migrations' => $root . '/migrations',
        'logs' => Env::get('LOG_DIR', $root . '/data/logs'),
        'data' => Env::get('DB_DIR', $root . '/data'),
        'locks' => Env::get('LOCKS_DIR', $root . '/data/locks'),
        'answers' => Env::get('ANSWER_DIR', $root . '/data/answers'),
        'sessions' => Env::get('SESSION_DIR', $root . '/data/sessions'),
    ],

    'db' => [
        'path' => Env::get('DB_PATH', $root . '/data/db/digestbot.sqlite'),
        'busy_timeout' => Env::int('DB_BUSY_TIMEOUT', 5000),
    ],

    'log' => [
        'level' => Env::get('LOG_LEVEL', 'info'),
    ],

    'security' => [
        'session_lifetime' => Env::int('SESSION_LIFETIME', 28800),
        'app_key' => Env::get('APP_KEY', ''),
    ],

    'gigachat' => [
        'ca_bundle' => Env::get('CA_BUNDLE', $root . '/resources/certs/russian_trusted_root_ca.pem'),
    ],

    'telegram' => [
        'api_url' => Env::get('TELEGRAM_API_URL', 'https://api.telegram.org'),
    ],

    'catalog' => [
        'allowed_roots' => array_values(array_filter(array_map(
            'trim',
            preg_split('/[:;]/', (string) Env::get('ALLOWED_ROOTS', '')) ?: []
        ))),
    ],

    'worker' => [
        'tick_seconds' => Env::int('SCHEDULER_TICK_SECONDS', 20),
        'concurrency' => Env::int('WORKER_CONCURRENCY', 2),
        'run_timeout' => Env::int('RUN_TIMEOUT_SECONDS', 600),
        'http_run_timeout' => Env::int('HTTP_RUN_TIMEOUT_SECONDS', 600),
    ],

    'retention' => [
        'history_days' => Env::int('HISTORY_RETENTION_DAYS', 90),
        'answers_days' => Env::int('ANSWERS_RETENTION_DAYS', 180),
    ],

    'admin' => [
        'user' => Env::get('ADMIN_USER', ''),
        'password' => Env::get('ADMIN_PASSWORD', ''),
    ],
];
