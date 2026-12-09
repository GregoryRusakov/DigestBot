<?php

declare(strict_types=1);

namespace DigestBot\Service\Catalog;

use DigestBot\Support\ProjectPath;

/**
 * Обход каталога бота: маски, лимиты, кодировки, защита от выхода за разрешённые корни.
 */
final class CatalogScanner
{
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    /** @var list<string> */
    private array $allowedRoots = [];

    /** @var list<string> */
    private array $invalidRoots = [];

    private bool $allowAll = false;

    /**
     * @param list<string> $allowedRoots
     */
    public function __construct(array $allowedRoots, private readonly ?string $projectRoot = null)
    {
        foreach ($allowedRoots as $root) {
            $root = trim((string) $root);

            if ($root === '') {
                continue;
            }

            // «*» — явное разрешение любого каталога. Пустой список таким не считается.
            if ($root === '*') {
                $this->allowAll = true;
                continue;
            }

            $real = realpath($root);

            if ($real === false || !is_dir($real)) {
                $this->invalidRoots[] = $root;
                continue;
            }

            $this->allowedRoots[] = $real;
        }

        $this->allowedRoots = array_values(array_unique($this->allowedRoots));
    }

    /**
     * @param array<string, mixed> $bot
     * @return array{
     *     ok: bool,
     *     error: ?string,
     *     files: list<array<string, mixed>>,
     *     warnings: list<string>,
     *     total_bytes: int,
     *     total_chars: int
     * }
     */
    public function scan(array $bot): array
    {
        $result = ['ok' => false, 'error' => null, 'files' => [], 'warnings' => [], 'total_bytes' => 0, 'total_chars' => 0];

        $configurationError = $this->configurationError();

        if ($configurationError !== null) {
            $result['error'] = $configurationError;

            return $result;
        }

        $path = trim((string) ($bot['catalog_path'] ?? ''));

        if ($path === '') {
            $result['error'] = 'Каталог не задан.';

            return $result;
        }

        $absolute = false;
        if (str_starts_with($path, '/') && !str_starts_with($path, '//')
            && !in_array('..', explode('/', $path), true)) {
            $absolute = realpath($path);
        }

        // Ранее заданные разрешённые абсолютные пути контейнера имеют приоритет.
        if ($absolute !== false && $this->isAllowed($absolute)) {
            $real = $absolute;
        } elseif ($this->projectRoot !== null) {
            $real = ProjectPath::resolve($path, $this->projectRoot) ?? $absolute;
        } else {
            $real = realpath($path);
        }

        if ($real === false || $real === null || !is_dir($real)) {
            $result['error'] = sprintf('Каталог не найден или недоступен: %s. Укажите существующую папку относительно папки проекта, например test-data/digests.', $path);

            return $result;
        }

        if (!$this->isAllowed($real)) {
            $result['error'] = sprintf('Каталог вне разрешённых корней: %s', $path);

            return $result;
        }

        $include = trim((string) ($bot['catalog_include_glob'] ?? '*.txt'));
        $exclude = trim((string) ($bot['catalog_exclude_glob'] ?? ''));
        $recursive = (int) ($bot['catalog_recursive'] ?? 0) === 1;
        $maxFiles = max(1, (int) ($bot['catalog_max_files'] ?? 20));
        $maxChars = max(1000, (int) ($bot['catalog_max_chars'] ?? 60000));
        $sort = (string) ($bot['catalog_sort'] ?? 'mtime');
        $onlyNew = (int) ($bot['catalog_new_files_only'] ?? 0) === 1;
        $zipEnabled = (int) ($bot['catalog_zip'] ?? 0) === 1;
        $lastRunAt = (int) ($bot['last_run_at'] ?? 0);

        $paths = [];
        foreach ($this->collect($real, $recursive, $include, $exclude, $result['warnings'], $zipEnabled) as $file) {
            $fileReal = realpath($file);

            // Повторная проверка уже конечного пути: закрывает обход через симлинки и подмену пути.
            if ($fileReal === false || !is_file($fileReal) || !$this->isAllowed($fileReal)) {
                $result['warnings'][] = sprintf('%s: путь вне разрешённых корней, пропущен.', basename($file));
                continue;
            }

            if ($onlyNew && $lastRunAt > 0 && (int) filemtime($fileReal) * 1000 < $lastRunAt) {
                continue;
            }

            $paths[] = $fileReal;
        }

        if ($paths === []) {
            $result['ok'] = true;
            $result['warnings'][] = 'Подходящих файлов не найдено.';

            return $result;
        }

        usort($paths, static function (string $a, string $b) use ($sort): int {
            if ($sort === 'name') {
                return strcmp(basename($a), basename($b));
            }

            return filemtime($b) <=> filemtime($a);
        });

        foreach ($paths as $file) {
            if (count($result['files']) >= $maxFiles) {
                $result['warnings'][] = sprintf('Достигнут лимит файлов: %d.', $maxFiles);
                break;
            }

            if ($zipEnabled && $this->isArchive($file)) {
                if (!$this->expandArchive($file, $real, $result, $include, $exclude, $maxFiles, $maxChars)) {
                    break;
                }

                continue;
            }

            if ($this->isArchive($file)) {
                $result['warnings'][] = sprintf(
                    '%s: архив пропущен — включите «Распаковывать zip-файлы».',
                    basename($file),
                );
                continue;
            }

            $size = (int) filesize($file);
            if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
                $result['warnings'][] = sprintf('%s: размер %d байт, пропущен.', basename($file), $size);
                continue;
            }

            $raw = file_get_contents($file);
            if ($raw === false) {
                $result['warnings'][] = sprintf('%s: не удалось прочитать.', basename($file));
                continue;
            }

            $relPath = ltrim(str_replace($real, '', $file), DIRECTORY_SEPARATOR);

            if (!$this->appendText($result, basename($file), $relPath, $size, (int) filemtime($file), $raw, $maxChars)) {
                break;
            }
        }

        $result['ok'] = true;

        return $result;
    }

    /**
     * Добавляет текст в результат с учётом лимита символов.
     * false — лимит выбран, дальше читать бессмысленно.
     *
     * @param array<string, mixed> $result
     */
    private function appendText(
        array &$result,
        string $displayName,
        string $relPath,
        int $size,
        int $mtime,
        string $raw,
        int $maxChars,
    ): bool {
        if (str_contains($raw, "\0")) {
            $result['warnings'][] = sprintf('%s: похоже на двоичный файл, пропущен.', $displayName);

            return true;
        }

        $encoding = $this->detectEncoding($raw);
        $text = $this->toUtf8($raw, $encoding);
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        $chars = mb_strlen($text);
        $remaining = $maxChars - (int) $result['total_chars'];
        $truncated = false;

        if ($chars > $remaining) {
            $text = mb_substr($text, 0, max(0, $remaining));
            $chars = mb_strlen($text);
            $truncated = true;
        }

        $result['total_chars'] = (int) $result['total_chars'] + $chars;
        $result['total_bytes'] = (int) $result['total_bytes'] + $size;

        $result['files'][] = [
            'path' => $relPath,
            'name' => $displayName,
            'rel_path' => $relPath,
            'size' => $size,
            'chars' => $chars,
            'mtime' => $mtime,
            'encoding' => $encoding,
            'truncated' => $truncated,
            'content' => $text,
        ];

        if ($truncated) {
            $result['warnings'][] = sprintf('Достигнут лимит символов: %d. Текст обрезан.', $maxChars);

            return false;
        }

        return true;
    }

    /**
     * Читает zip прямо в память: на диск ничего не распаковываем.
     * false — упёрлись в лимит, обход каталога можно прекращать.
     *
     * @param array<string, mixed> $result
     */
    private function expandArchive(
        string $file,
        string $root,
        array &$result,
        string $include,
        string $exclude,
        int $maxFiles,
        int $maxChars,
    ): bool {
        $archiveName = basename($file);
        $zip = new \ZipArchive();

        if ($zip->open($file) !== true) {
            $result['warnings'][] = sprintf('%s: не удалось открыть архив, пропущен.', $archiveName);

            return true;
        }

        $rootRel = ltrim(str_replace($root, '', $file), DIRECTORY_SEPARATOR);

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (count($result['files']) >= $maxFiles) {
                    $result['warnings'][] = sprintf('Достигнут лимит файлов: %d.', $maxFiles);

                    return false;
                }

                $entry = str_replace('\\', '/', (string) $zip->getNameIndex($index));

                if ($entry === '' || str_ends_with($entry, '/')) {
                    continue;
                }

                $segments = explode('/', $entry);

                // Защита от zip-slip: имя не должно уводить за пределы архива.
                if (str_starts_with($entry, '/') || in_array('..', $segments, true)) {
                    $result['warnings'][] = sprintf('%s: подозрительный путь «%s», пропущен.', $archiveName, $entry);
                    continue;
                }

                $base = basename($entry);

                if ($exclude !== '' && fnmatch($exclude, $base)) {
                    continue;
                }

                if ($include !== '' && !fnmatch($include, $base)) {
                    continue;
                }

                if (strtolower(pathinfo($base, PATHINFO_EXTENSION)) === 'zip') {
                    $result['warnings'][] = sprintf('%s/%s: вложенный архив не раскрываем.', $archiveName, $entry);
                    continue;
                }

                $stat = $zip->statIndex($index);
                $size = (int) ($stat['size'] ?? 0);
                $mtime = (int) ($stat['mtime'] ?? time());

                if ($size <= 0 || $size > self::MAX_FILE_BYTES) {
                    $result['warnings'][] = sprintf('%s/%s: размер %d байт, пропущен.', $archiveName, $entry, $size);
                    continue;
                }

                $raw = $zip->getFromIndex($index);

                if ($raw === false) {
                    $result['warnings'][] = sprintf('%s/%s: не удалось прочитать из архива.', $archiveName, $entry);
                    continue;
                }

                $displayName = $archiveName . '/' . $entry;
                $relPath = $rootRel . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry);

                if (!$this->appendText($result, $displayName, $relPath, $size, $mtime, $raw, $maxChars)) {
                    return false;
                }
            }
        } finally {
            $zip->close();
        }

        return true;
    }

    private function isArchive(string $path): bool
    {
        return strtolower((string) pathinfo($path, PATHINFO_EXTENSION)) === 'zip';
    }

    public function isAllowed(string $realPath): bool
    {
        if ($this->allowAll) {
            return true;
        }

        if ($this->allowedRoots === [] || trim($realPath) === '') {
            return false;
        }

        $path = realpath($realPath);

        if ($path === false) {
            return false;
        }

        foreach ($this->allowedRoots as $root) {
            if ($this->isWithin($path, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Сообщает, почему проверка каталогов невозможна. null — конфигурация пригодна.
     */
    private function configurationError(): ?string
    {
        if ($this->allowAll || $this->allowedRoots !== []) {
            return null;
        }

        if ($this->invalidRoots !== []) {
            return sprintf(
                'Проверить файлы не удалось: папки, в которых приложению разрешено искать файлы, недоступны: %s. Создайте эти папки внутри контейнера или подключите их к Docker и проверьте настройку ALLOWED_ROOTS.',
                implode(', ', $this->invalidRoots),
            );
        }

        return 'Разрешённые корни каталогов не заданы (ALLOWED_ROOTS). Работа с каталогами недоступна.';
    }

    private function isWithin(string $path, string $root): bool
    {
        $path = $this->normalizeForComparison($path);
        $root = $this->normalizeForComparison($root);

        if ($path === $root) {
            return true;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR);

        // Корень «/» (или «C:\»): разделитель уже срезан, сравниваем с самим разделителем.
        if ($prefix === '') {
            return str_starts_with($path, DIRECTORY_SEPARATOR);
        }

        return str_starts_with($path, $prefix . DIRECTORY_SEPARATOR);
    }

    private function normalizeForComparison(string $path): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return strtolower(str_replace('/', '\\', $path));
        }

        return $path;
    }

    /**
     * @param list<string> $warnings
     * @return list<string>
     */
    private function collect(
        string $directory,
        bool $recursive,
        string $include,
        string $exclude,
        array &$warnings,
        bool $includeArchives = false,
    ): array {
        $items = scandir($directory);
        if ($items === false) {
            $warnings[] = sprintf('Не удалось прочитать каталог: %s', $directory);

            return [];
        }

        $files = [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory . DIRECTORY_SEPARATOR . $item;

            // Симлинк может увести за пределы разрешённого корня — не ходим по нему.
            if (is_link($path)) {
                $warnings[] = sprintf('%s: символическая ссылка, пропущена.', $item);
                continue;
            }

            if (is_dir($path)) {
                if ($recursive && !$this->isSkippedDirectory($item)) {
                    $files = array_merge($files, $this->collect($path, true, $include, $exclude, $warnings, $includeArchives));
                }

                continue;
            }

            if (!is_file($path) || str_starts_with($item, '.')) {
                continue;
            }

            // Архивы берём всегда: маска фильтрует уже их содержимое.
            $isArchive = strtolower(pathinfo($item, PATHINFO_EXTENSION)) === 'zip';

            if ($include !== '' && !fnmatch($include, $item) && !($includeArchives && $isArchive)) {
                continue;
            }

            if ($exclude !== '' && fnmatch($exclude, $item)) {
                continue;
            }

            $files[] = $path;
        }

        return $files;
    }

    private function isSkippedDirectory(string $name): bool
    {
        return in_array($name, ['node_modules', '__pycache__', 'vendor'], true) || str_starts_with($name, '.');
    }

    private function detectEncoding(string $raw): string
    {
        $detected = mb_detect_encoding($raw, ['UTF-8', 'Windows-1251', 'KOI8-R', 'ISO-8859-5'], true);

        return $detected === false ? 'UTF-8' : $detected;
    }

    private function toUtf8(string $raw, string $encoding): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        if ($encoding === 'UTF-8') {
            return $raw;
        }

        $converted = mb_convert_encoding($raw, 'UTF-8', $encoding);

        return $converted === false ? $raw : $converted;
    }
}
