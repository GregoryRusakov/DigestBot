<?php

declare(strict_types=1);

namespace DigestBot\Support;

/**
 * Обёртка над сессией PHP: единые параметры cookie, вспышки сообщений (flash).
 */
final class Session
{
    private bool $started = false;

    /**
     * @param array{path: string, lifetime: int} $config
     * @param array{url: string} $app
     */
    public function __construct(
        private readonly array $config,
        private readonly array $app,
    ) {
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;

            return;
        }

        $path = $this->config['path'];
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new \RuntimeException(sprintf('Не удалось создать каталог сессий: %s', $path));
        }

        session_save_path($path);
        session_name('digestbot_session');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => str_starts_with($this->app['url'], 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        $this->started = true;

        $lastActivity = (int) ($_SESSION['_last_activity'] ?? 0);
        $lifetime = $this->config['lifetime'];

        if ($lastActivity > 0 && (time() - $lastActivity) > $lifetime) {
            $_SESSION = [];
            session_regenerate_id(true);
        }

        $_SESSION['_last_activity'] = time();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function destroy(): void
    {
        $_SESSION = [];

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
            session_destroy();
        }

        $this->started = false;
    }

    public function flash(string $type, string $message): void
    {
        $this->set('_flash', ['type' => $type, 'message' => $message]);
    }

    /**
     * @return array{type: string, message: string}|null
     */
    public function consumeFlash(): ?array
    {
        $flash = $this->get('_flash');
        $this->remove('_flash');

        return is_array($flash) ? $flash : null;
    }
}
