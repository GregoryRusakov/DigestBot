<?php

declare(strict_types=1);

namespace DigestBot\Repository;

use PDO;
use Ramsey\Uuid\Uuid;

final class UserRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUsername(string $username): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $statement->execute([$username]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $statement->execute([$id]);

        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    public function create(string $username, string $passwordHash, string $role = 'user'): string
    {
        $id = Uuid::uuid4()->toString();
        $now = (int) (microtime(true) * 1000);

        $statement = $this->pdo->prepare(
            'INSERT INTO users (id, username, password_hash, role, is_active, failed_attempts, created_at, updated_at)
             VALUES (?, ?, ?, ?, 1, 0, ?, ?)'
        );
        $statement->execute([$id, $username, $passwordHash, $role, $now, $now]);

        return $id;
    }

    public function recordFailure(string $id, int $threshold, int $lockSeconds): void
    {
        $now = (int) (microtime(true) * 1000);

        $statement = $this->pdo->prepare('SELECT failed_attempts FROM users WHERE id = ?');
        $statement->execute([$id]);
        $attempts = (int) $statement->fetchColumn() + 1;

        if ($attempts >= $threshold) {
            $update = $this->pdo->prepare(
                'UPDATE users SET failed_attempts = 0, locked_until = ?, updated_at = ? WHERE id = ?'
            );
            $update->execute([$now + $lockSeconds * 1000, $now, $id]);

            return;
        }

        $update = $this->pdo->prepare('UPDATE users SET failed_attempts = ?, updated_at = ? WHERE id = ?');
        $update->execute([$attempts, $now, $id]);
    }

    public function recordSuccess(string $id): void
    {
        $now = (int) (microtime(true) * 1000);

        $statement = $this->pdo->prepare(
            'UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = ?, updated_at = ? WHERE id = ?'
        );
        $statement->execute([$now, $now, $id]);
    }

    public function updatePasswordHash(string $id, string $hash): void
    {
        $statement = $this->pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?');
        $statement->execute([$hash, (int) (microtime(true) * 1000), $id]);
    }

    public function update(string $id, string $username, string $role, bool $isActive): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET username = ?, role = ?, is_active = ?, updated_at = ? WHERE id = ?'
        );
        $statement->execute([
            $username,
            $role,
            $isActive ? 1 : 0,
            (int) (microtime(true) * 1000),
            $id,
        ]);
    }

    public function unlock(string $id): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE users SET failed_attempts = 0, locked_until = NULL, updated_at = ? WHERE id = ?'
        );
        $statement->execute([(int) (microtime(true) * 1000), $id]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->pdo->query('SELECT * FROM users ORDER BY username')->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    public function ownerOptions(): array
    {
        return $this->pdo->query('SELECT id, username, is_active FROM users ORDER BY username')->fetchAll();
    }

    public function countAdmins(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
    }

    public function count(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    }
}
