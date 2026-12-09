<?php

declare(strict_types=1);

namespace DigestBot\Security;

use DigestBot\Repository\AuditRepository;
use DigestBot\Repository\UserRepository;
use DigestBot\Support\Session;

/**
 * Вход в систему: проверка пароля, блокировка после серии неудач, аудит.
 */
final class Auth
{
    public const MAX_ATTEMPTS = 5;
    public const LOCK_SECONDS = 900;

    /** @var array<string, mixed>|null */
    private ?array $currentUser = null;
    private bool $resolved = false;

    public function __construct(
        private readonly UserRepository $users,
        private readonly AuditRepository $audit,
        private readonly Session $session,
    ) {
    }

    public static function hash(string $password): string
    {
        return password_hash($password, self::algorithm());
    }

    /**
     * @return array{ok: bool, reason: ?string, user: ?array<string, mixed>}
     */
    public function attempt(string $username, string $password, string $ip): array
    {
        $username = trim($username);
        $user = $username === '' ? null : $this->users->findByUsername($username);

        if ($user === null) {
            // Тратим время так же, как на настоящую проверку, чтобы не выдавать отсутствие пользователя.
            password_hash($password, self::algorithm());

            $this->audit->log(null, 'auth.login_failed', 'user', null, ['username' => $username], $ip);

            return ['ok' => false, 'reason' => 'invalid', 'user' => null];
        }

        if ((int) $user['is_active'] !== 1) {
            $this->audit->log((string) $user['id'], 'auth.login_denied', 'user', (string) $user['id'], ['reason' => 'inactive'], $ip);

            return ['ok' => false, 'reason' => 'inactive', 'user' => null];
        }

        $lockedUntil = (int) ($user['locked_until'] ?? 0);
        if ($lockedUntil > (int) (microtime(true) * 1000)) {
            $this->audit->log((string) $user['id'], 'auth.login_denied', 'user', (string) $user['id'], ['reason' => 'locked'], $ip);

            return ['ok' => false, 'reason' => 'locked', 'user' => null];
        }

        if (!password_verify($password, (string) $user['password_hash'])) {
            $this->users->recordFailure((string) $user['id'], self::MAX_ATTEMPTS, self::LOCK_SECONDS);
            $this->audit->log((string) $user['id'], 'auth.login_failed', 'user', (string) $user['id'], null, $ip);

            return ['ok' => false, 'reason' => 'invalid', 'user' => null];
        }

        if (password_needs_rehash((string) $user['password_hash'], self::algorithm())) {
            $this->users->updatePasswordHash((string) $user['id'], self::hash($password));
        }

        $this->users->recordSuccess((string) $user['id']);
        $this->login($user);
        $this->audit->log((string) $user['id'], 'auth.login', 'user', (string) $user['id'], null, $ip);

        return ['ok' => true, 'reason' => null, 'user' => $user];
    }

    /**
     * @param array<string, mixed> $user
     */
    public function login(array $user): void
    {
        $this->session->regenerate();
        $this->session->set('user_id', (string) $user['id']);
        $this->currentUser = $user;
        $this->resolved = true;
    }

    public function logout(string $ip = ''): void
    {
        $user = $this->user();

        if ($user !== null) {
            $this->audit->log((string) $user['id'], 'auth.logout', 'user', (string) $user['id'], null, $ip);
        }

        $this->session->destroy();
        $this->currentUser = null;
        $this->resolved = true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function user(): ?array
    {
        if ($this->resolved) {
            return $this->currentUser;
        }

        $this->resolved = true;
        $id = $this->session->get('user_id');

        if (!is_string($id) || $id === '') {
            return null;
        }

        $user = $this->users->findById($id);

        if ($user === null || (int) $user['is_active'] !== 1) {
            $this->session->remove('user_id');

            return null;
        }

        return $this->currentUser = $user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function isAdmin(): bool
    {
        return ($this->user()['role'] ?? null) === 'admin';
    }

    public static function algorithm(): string|int
    {
        return in_array(PASSWORD_ARGON2ID, password_algos(), true) ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    }
}
