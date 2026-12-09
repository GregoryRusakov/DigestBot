<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Exception\HttpForbiddenException;
use DigestBot\Security\Auth;

final class AdminMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Auth $auth)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (!$this->auth->isAdmin()) {
            throw new HttpForbiddenException($request, 'Действие доступно только администратору.');
        }

        return $handler->handle($request);
    }
}
