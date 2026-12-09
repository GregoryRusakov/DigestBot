<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Склеивает адреса с лишней косой чертой на конце: /bots/ → /bots.
 */
final class TrailingSlashMiddleware implements MiddlewareInterface
{
    public function process(Request $request, Handler $handler): Response
    {
        $path = $request->getUri()->getPath();

        if ($path !== '/' && str_ends_with($path, '/')) {
            $request = $request->withUri($request->getUri()->withPath(rtrim($path, '/')));
        }

        return $handler->handle($request);
    }
}
