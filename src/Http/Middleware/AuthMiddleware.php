<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Psr7\Response as SlimResponse;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;

final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if ($this->auth->check()) {
            return $handler->handle($request);
        }

        $path = $request->getUri()->getPath();
        if ($path !== '/' && $path !== '') {
            $this->session->set('_intended', $path);
        }

        return (new SlimResponse())
            ->withHeader('Location', '/login')
            ->withStatus(302);
    }
}
