<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class HealthController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $database = 'ok';
        $schema = 'ok';
        $code = 200;

        try {
            $this->pdo->query('SELECT 1');
        } catch (PDOException $e) {
            $database = 'error';
            $schema = 'unknown';
            $code = 503;
        }

        if ($code === 200) {
            try {
                $this->pdo->query('SELECT COUNT(*) FROM schema_migrations');
            } catch (PDOException) {
                $schema = 'pending';
            }
        }

        $payload = [
            'status' => $code === 200 ? 'ok' : 'error',
            'app' => 'DigestBot',
            'time' => gmdate('c'),
            'checks' => [
                'database' => $database,
                'schema' => $schema,
                'php' => PHP_VERSION,
            ],
        ];

        $response->getBody()->write((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($code);
    }
}
