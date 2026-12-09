<?php

declare(strict_types=1);

namespace DigestBot\Support;

use PDO;
use DigestBot\Repository\UserRepository;
use DigestBot\Security\Auth;

/**
 * Первичный администратор: создаётся только в пустой базе и только если заданы логин и пароль.
 */
final class AdminSeeder
{
    public static function ensure(PDO $pdo, string $username, string $password): ?string
    {
        $username = trim($username);

        if ($username === '' || $password === '') {
            return null;
        }

        $users = new UserRepository($pdo);

        if ($users->count() > 0) {
            return null;
        }

        return $users->create($username, Auth::hash($password), 'admin');
    }
}
