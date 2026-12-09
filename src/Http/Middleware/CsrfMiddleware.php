<?php

declare(strict_types=1);

namespace DigestBot\Http\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Exception\HttpBadRequestException;
use DigestBot\Support\Session;

final class CsrfMiddleware implements MiddlewareInterface
{
    private const METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(private readonly Session $session)
    {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (!in_array(strtoupper($request->getMethod()), self::METHODS, true)) {
            return $handler->handle($request);
        }

        $expected = (string) $this->session->get('_csrf', '');
        $provided = $request->getHeaderLine('X-CSRF-Token');

        if ($provided === '') {
            $body = $request->getParsedBody();

            // Не полагаемся на порядок middleware: если тело ещё не разобрано, разбираем сами.
            if (!is_array($body)) {
                $stream = $request->getBody();
                parse_str((string) $stream, $parsed);

                if ($stream->isSeekable()) {
                    $stream->rewind();
                }

                $body = $parsed;
                $request = $request->withParsedBody($parsed);
            }

            if (isset($body['_csrf'])) {
                $provided = (string) $body['_csrf'];
            }
        }

        if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
            throw new HttpBadRequestException($request, 'Сессия устарела. Обновите страницу и повторите.');
        }

        return $handler->handle($request);
    }
}
