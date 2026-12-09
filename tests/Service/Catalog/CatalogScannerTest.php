<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Catalog;

use PHPUnit\Framework\TestCase;
use DigestBot\Service\Catalog\CatalogScanner;

final class CatalogScannerTest extends TestCase
{
    private string $base = '';

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'digestbot-scanner-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    public function testEmptyRootsDenyScan(): void
    {
        $catalog = $this->directory('catalog');
        $this->file($catalog, 'report.txt', 'данные');

        $result = (new CatalogScanner([]))->scan(['catalog_path' => $catalog]);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('ALLOWED_ROOTS', (string) $result['error']);
    }

    public function testWildcardAllowsAnyDirectory(): void
    {
        $catalog = $this->directory('catalog');
        $this->file($catalog, 'report.txt', 'данные');

        $result = (new CatalogScanner(['*']))->scan(['catalog_path' => $catalog]);

        self::assertTrue($result['ok']);
        self::assertCount(1, $result['files']);
    }

    public function testPathInsideRootIsAllowed(): void
    {
        $root = $this->directory('catalogs');
        $catalog = $this->directory('catalogs' . DIRECTORY_SEPARATOR . 'bot');
        $this->file($catalog, 'report.txt', 'данные');

        $result = (new CatalogScanner([$root]))->scan(['catalog_path' => $catalog]);

        self::assertTrue($result['ok']);
        self::assertCount(1, $result['files']);
    }

    public function testSiblingWithSamePrefixIsRejected(): void
    {
        $root = $this->directory('catalogs');
        $sibling = $this->directory('catalogs-evil');
        $this->file($sibling, 'secret.txt', 'чужие данные');

        $result = (new CatalogScanner([$root]))->scan(['catalog_path' => $sibling]);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('вне разрешённых корней', (string) $result['error']);
    }

    public function testMissingRootIsReported(): void
    {
        $missing = $this->base . DIRECTORY_SEPARATOR . 'missing';

        $result = (new CatalogScanner([$missing]))->scan(['catalog_path' => $this->base]);

        self::assertFalse($result['ok']);
        self::assertStringContainsString('недоступны', (string) $result['error']);
    }

    public function testSymlinksAreSkipped(): void
    {
        $catalog = $this->directory('catalog');
        $outside = $this->directory('outside');
        $this->file($outside, 'secret.txt', 'чужие данные');

        if (!@symlink($outside . DIRECTORY_SEPARATOR . 'secret.txt', $catalog . DIRECTORY_SEPARATOR . 'link.txt')) {
            self::markTestSkipped('Симлинки недоступны в этой среде.');
        }

        $result = (new CatalogScanner([$catalog]))->scan(['catalog_path' => $catalog]);

        self::assertTrue($result['ok']);
        self::assertCount(0, $result['files']);
        self::assertStringContainsString('символическая ссылка', implode("\n", $result['warnings']));
    }

    public function testZipIsSkippedWhenFlagIsOff(): void
    {
        $catalog = $this->directory('catalog');
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', ['январь.txt' => 'данные января']);

        $result = (new CatalogScanner([$catalog]))->scan(['catalog_path' => $catalog]);

        self::assertTrue($result['ok']);
        self::assertCount(0, $result['files']);
    }

    public function testZipContentsAreReadWhenFlagIsOn(): void
    {
        $catalog = $this->directory('catalog');
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', [
            'январь.txt' => 'данные января',
            'вложенный/февраль.txt' => 'данные февраля',
        ]);

        $result = (new CatalogScanner([$catalog]))->scan([
            'catalog_path' => $catalog,
            'catalog_zip' => 1,
            'catalog_include_glob' => '*.txt',
        ]);

        self::assertTrue($result['ok']);
        self::assertCount(2, $result['files']);
        self::assertSame('report.zip/январь.txt', $result['files'][0]['name']);
        self::assertStringContainsString('данные января', $result['files'][0]['content']);
        self::assertSame('report.zip', explode(DIRECTORY_SEPARATOR, (string) $result['files'][0]['rel_path'])[0]);
        self::assertStringContainsString('данные февраля', $result['files'][1]['content']);
    }

    public function testZipRespectsIncludeMaskForEntries(): void
    {
        $catalog = $this->directory('catalog');
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', [
            'отчёт.txt' => 'текст',
            'сводка.md' => 'markdown',
        ]);

        $result = (new CatalogScanner([$catalog]))->scan([
            'catalog_path' => $catalog,
            'catalog_zip' => 1,
            'catalog_include_glob' => '*.md',
        ]);

        self::assertCount(1, $result['files']);
        self::assertSame('report.zip/сводка.md', $result['files'][0]['name']);
    }

    public function testZipSkipsSuspiciousEntryPaths(): void
    {
        $catalog = $this->directory('catalog');
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', [
            '../выход.txt' => 'плохое имя',
            'нормальный.txt' => 'хорошее имя',
        ]);

        $result = (new CatalogScanner([$catalog]))->scan([
            'catalog_path' => $catalog,
            'catalog_zip' => 1,
        ]);

        self::assertCount(1, $result['files']);
        self::assertSame('report.zip/нормальный.txt', $result['files'][0]['name']);
        self::assertStringContainsString('подозрительный путь', implode("\n", $result['warnings']));
    }

    public function testNestedZipIsNotExpanded(): void
    {
        $catalog = $this->directory('catalog');
        $inner = $catalog . DIRECTORY_SEPARATOR . 'inner.zip';
        $this->zip($inner, ['внутри.txt' => 'глубоко']);
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', ['inner.zip' => (string) file_get_contents($inner)]);
        @unlink($inner);

        $result = (new CatalogScanner([$catalog]))->scan([
            'catalog_path' => $catalog,
            'catalog_zip' => 1,
            'catalog_include_glob' => '*.zip',
        ]);

        self::assertCount(0, $result['files']);
        self::assertStringContainsString('вложенный архив', implode("\n", $result['warnings']));
    }

    public function testBinaryEntryInsideZipIsSkipped(): void
    {
        $catalog = $this->directory('catalog');
        $this->zip($catalog . DIRECTORY_SEPARATOR . 'report.zip', ['данные.txt' => "текст\0бинарный"]);

        $result = (new CatalogScanner([$catalog]))->scan([
            'catalog_path' => $catalog,
            'catalog_zip' => 1,
        ]);

        self::assertCount(0, $result['files']);
        self::assertStringContainsString('двоичный файл', implode("\n", $result['warnings']));
    }

    /**
     * @param array<string, string> $entries
     */
    private function zip(string $path, array $entries): void
    {
        $zip = new \ZipArchive();

        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            self::markTestSkipped('Расширение zip недоступно.');
        }

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();
    }

    private function directory(string $relative): string
    {
        $path = $this->base . DIRECTORY_SEPARATOR . $relative;

        if (!is_dir($path)) {
            mkdir($path, 0775, true);
        }

        return $path;
    }

    private function file(string $directory, string $name, string $content): void
    {
        file_put_contents($directory . DIRECTORY_SEPARATOR . $name, $content);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path) || !str_starts_with($path, sys_get_temp_dir())) {
            return;
        }

        $items = scandir($path);

        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $item;

            if (is_link($child)) {
                @unlink($child);
            } elseif (is_dir($child)) {
                $this->removeDirectory($child);
            } else {
                @unlink($child);
            }
        }

        @rmdir($path);
    }
}
