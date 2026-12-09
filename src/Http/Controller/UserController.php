<?php

declare(strict_types=1);

namespace DigestBot\Http\Controller;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;
use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;
use DigestBot\Support\Session;

final class UserController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuditRepository $audit,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Twig $twig,
    ) {
    }

    public function index(Request $request, Response $response): Response
    {
        return $this->twig->render($response, 'users/index.twig', [
            'users' => $this->users->all(),
            'now' => (int) (microtime(true) * 1000),
        ]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->renderForm($response, ['id' => '', 'username' => '', 'role' => 'user', 'is_active' => 1], true);
    }

    public function store(Request $request, Response $response): Response
    {
        $body = (array) $request->getParsedBody();
        $username = trim((string) ($body['username'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        $role = ($body['role'] ?? 'user') === 'admin' ? 'admin' : 'user';

        $errors = $this->validateUsername($username);

        if (mb_strlen($password) < 8) {
            $errors[] = 'Пароль должен быть не короче 8 символов.';
        }

        if ($errors !== []) {
            return $this->renderForm(
                $response,
                ['id' => '', 'username' => $username, 'role' => $role, 'is_active' => 1],
                true,
                $errors,
            );
        }

        $id = $this->users->create($username, Auth::hash($password), $role);
        $this->audit->log($this->userId(), 'user.created', 'user', $id, ['username' => $username, 'role' => $role]);
        $this->session->flash('success', sprintf('Пользователь %s создан.', $username));

        return $this->redirect($response, '/users');
    }

    public function edit(Request $request, Response $response, array $args): Response
    {
        return $this->renderForm($response, $this->findOrFail($request, (string) $args['id']), false);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $id = (string) $args['id'];
        $user = $this->findOrFail($request, $id);
        $body = (array) $request->getParsedBody();

        $username = trim((string) ($body['username'] ?? ''));
        $role = ($body['role'] ?? 'user') === 'admin' ? 'admin' : 'user';
        $isActive = isset($body['is_active']) ? 1 : 0;
        $password = (string) ($body['password'] ?? '');

        $errors = $this->validateUsername($username, $id);

        if ($password !== '' && mb_strlen($password) < 8) {
            $errors[] = 'Новый пароль должен быть не короче 8 символов.';
        }

        $wasAdmin = (string) $user['role'] === 'admin';
        $losesAdmin = $wasAdmin && ($role !== 'admin' || $isActive === 0);

        if ($losesAdmin && $this->users->countAdmins() <= 1) {
            $errors[] = 'Нельзя оставить систему без администратора.';
        }

        if ($errors !== []) {
            return $this->renderForm(
                $response,
                array_merge($user, ['username' => $username, 'role' => $role, 'is_active' => $isActive]),
                false,
                $errors,
            );
        }

        $this->users->update($id, $username, $role, $isActive === 1);

        if ($password !== '') {
            $this->users->updatePasswordHash($id, Auth::hash($password));
            $this->users->unlock($id);
        }

        $this->audit->log($this->userId(), 'user.updated', 'user', $id, [
            'username' => $username,
            'role' => $role,
            'active' => $isActive,
        ]);
        $this->session->flash('success', 'Пользователь обновлён.');

        return $this->redirect($response, '/users');
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $errors
     */
    private function renderForm(Response $response, array $data, bool $isNew, array $errors = []): Response
    {
        return $this->twig->render($response, 'users/form.twig', [
            'item' => $data,
            'is_new' => $isNew,
            'errors' => $errors,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function findOrFail(Request $request, string $id): array
    {
        $user = $this->users->findById($id);

        if ($user === null) {
            throw new HttpNotFoundException($request, 'Пользователь не найден.');
        }

        return $user;
    }

    /**
     * @return list<string>
     */
    private function validateUsername(string $username, ?string $exceptId = null): array
    {
        $errors = [];

        if ($username === '' || mb_strlen($username) > 64) {
            return ['Логин обязателен и не длиннее 64 символов.'];
        }

        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $username)) {
            $errors[] = 'В логине допустимы латинские буквы, цифры, точка, дефис и подчёркивание.';
        }

        $existing = $this->users->findByUsername($username);
        if ($existing !== null && (string) $existing['id'] !== $exceptId) {
            $errors[] = 'Такой логин уже занят.';
        }

        return $errors;
    }

    private function userId(): ?string
    {
        $user = $this->auth->user();

        return $user === null ? null : (string) $user['id'];
    }

    private function redirect(Response $response, string $location): Response
    {
        return $response->withHeader('Location', $location)->withStatus(302);
    }
}
