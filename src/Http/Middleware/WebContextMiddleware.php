<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Views\Twig;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;

/**
 * Подкладывает в Twig общие переменные: пользователя, CSRF-токен, вспышку.
 */
final class WebContextMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Twig $twig,
        private readonly Auth $auth,
        private readonly Session $session,
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if ($this->session->get('_csrf') === null) {
            $this->session->set('_csrf', bin2hex(random_bytes(32)));
        }

        $user = $this->auth->user();
        $environment = $this->twig->getEnvironment();

        $path = $request->getUri()->getPath();
        $section = match (true) {
            str_starts_with($path, '/bots') => 'bots',
            str_starts_with($path, '/credentials') => 'credentials',
            str_starts_with($path, '/journal') => 'journal',
            str_starts_with($path, '/users') => 'users',
            default => 'home',
        };

        $environment->addGlobal('current_page', $section);
        $environment->addGlobal('current_user', $user);

        $assets = dirname(__DIR__, 3) . '/public/assets';
        $version = max(
            is_file($assets . '/css/app.css') ? (int) filemtime($assets . '/css/app.css') : 0,
            is_file($assets . '/js/app.js') ? (int) filemtime($assets . '/js/app.js') : 0,
            is_file($assets . '/js/theme.js') ? (int) filemtime($assets . '/js/theme.js') : 0,
        );
        $environment->addGlobal('asset_version', (string) max(1, $version));
        $environment->addGlobal('csrf_token', (string) $this->session->get('_csrf'));
        $environment->addGlobal('flash', $this->session->consumeFlash());

        return $handler->handle($request);
    }
}
