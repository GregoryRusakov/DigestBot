<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use DigestBot\Support\Session;

final class SessionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Session $session)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        $this->session->start();

        return $handler->handle($request);
    }
}
