<?php

declare(strict_types=1);

namespace DigestBot\Support;

/** Пути пользователя относительно каталога проекта. */
final class ProjectPath
{
    public static function resolve(string $path, string $root): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_starts_with($path, '//') || preg_match('/^[a-zA-Z]:/', $path)) {
            return null;
        }

        $path = ltrim($path, '/');
        if ($path === '') {
            return null;
        }

        $parts = explode('/', $path);
        if (in_array('..', $parts, true)) {
            return null;
        }

        $realRoot = realpath($root);
        $resolved = $realRoot === false ? false : realpath($realRoot . '/' . $path);
        if ($resolved === false || !is_dir($resolved)) {
            return null;
        }

        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if ($resolved !== $realRoot && !str_starts_with($resolved, $prefix)) {
            return null;
        }

        return $resolved;
    }
}
