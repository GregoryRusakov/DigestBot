<?php

declare(strict_types=1);

namespace DigestBot\Tests\Service\Catalog;

use DigestBot\Service\Catalog\CatalogScanner;
use DigestBot\Service\Gigachat\AnswerWriter;
use DigestBot\Support\ProjectPath;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProjectPathsTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function testRelativeWindowsPathIsResolved(): void
    {
        self::assertSame(realpath($this->root() . '/tests/Service'), ProjectPath::resolve('tests\\Service', $this->root()));
    }

    public function testPathCannotEscapeProject(): void
    {
        self::assertNull(ProjectPath::resolve('../', $this->root()));
        self::assertNull(ProjectPath::resolve('/../', $this->root()));
        self::assertNull(ProjectPath::resolve('//server/share', $this->root()));
        self::assertNull(ProjectPath::resolve('Q:\\outside', $this->root()));
    }

    public function testProjectPathsAllowOptionalSlashes(): void
    {
        $expected = realpath($this->root() . '/tests/Service');
        foreach (['tests/Service', '/tests/Service', 'tests/Service/', '/tests/Service/'] as $path) {
            self::assertSame($expected, ProjectPath::resolve($path, $this->root()));
        }
    }

    public function testScannerReadsRelativeProjectPath(): void
    {
        $scanner = new CatalogScanner([$this->root()], $this->root());
        $result = $scanner->scan(['catalog_path' => '/./', 'catalog_include_glob' => 'README.md']);

        self::assertTrue($result['ok']);
        self::assertCount(1, $result['files']);
        self::assertSame('README.md', $result['files'][0]['name']);
    }

    public function testWriterRejectsPathOutsideProject(): void
    {
        $this->expectException(RuntimeException::class);
        (new AnswerWriter($this->root()))->save('../', 'ответ', 'UTC');
    }
}
