<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;

final class AuthController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Twig $twig,
    ) {
    }

    public function showLogin(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'login.twig', [
            'next' => (string) ($request->getQueryParams()['next'] ?? ''),
        ]);
    }

    public function login(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');

        if ($username === '' || $password === '') {
            $this->session->flash('error', 'Введите логин и пароль.');

            return $this->redirect($response, '/login');
        }

        $ip = $this->clientIp($request);
        $result = $this->auth->attempt($username, $password, $ip);

        if ($result['ok'] !== true) {
            $message = $result['reason'] === 'locked'
                ? 'Слишком много неудачных попыток. Вход заблокирован на 15 минут.'
                : 'Неверный логин или пароль.';

            $this->session->flash('error', $message);

            return $this->redirect($response, '/login');
        }

        $intended = (string) $this->session->get('_intended', '');
        $this->session->remove('_intended');

        return $this->redirect($response, $intended !== '' && str_starts_with($intended, '/') ? $intended : '/');
    }

    public function logout(Request $request, Response $response): Response
    {
        $this->auth->logout($this->clientIp($request));

        return $this->redirect($response, '/login');
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }

    private function clientIp(Request $request): string
    {
        $server = $request->getServerParams();
        $forwarded = $request->getHeaderLine('X-Forwarded-For');

        if ($forwarded !== '') {
            $first = explode(',', $forwarded)[0];

            return trim($first);
        }

        return (string) ($server['REMOTE_ADDR'] ?? '');
    }
}
