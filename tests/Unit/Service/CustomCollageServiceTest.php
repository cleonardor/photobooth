<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\CustomCollageException;
use Photobooth\Service\CustomCollageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CustomCollageServiceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc-' . uniqid();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->dir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function writeLayout(string $orientation, string $id, string $contents): void
    {
        @mkdir($this->dir . '/' . $orientation, 0775, true);
        file_put_contents($this->dir . '/' . $orientation . '/' . $id . '.json', $contents);
    }

    private function service(): CustomCollageService
    {
        return new CustomCollageService($this->dir);
    }

    #[DataProvider('slugProvider')]
    public function testSlugify(string $name, string $expected): void
    {
        $this->assertSame($expected, CustomCollageService::slugify($name));
    }

    public static function slugProvider(): array
    {
        return [
            ['Navidad 2 + 2 (Option 1)', 'navidad-2-2-option-1'],
            ['Boda Ñandú', 'boda-nandu'],
            ['  Mi   Collage  ', 'mi-collage'],
            ['+++', ''],
        ];
    }

    #[DataProvider('idProvider')]
    public function testBuildId(string $name, bool $duplicate, string $expected): void
    {
        $this->assertSame($expected, CustomCollageService::buildId($name, $duplicate));
    }

    public static function idProvider(): array
    {
        return [
            ['Boda Ana', false, 'boda-ana'],
            ['Boda Ana', true, '2x-boda-ana'],
            ['2x4 Boda', true, '2x4-boda'],
            ['2x4 Boda', false, '2x4-boda'],
            ['2x Boda', true, '2x-boda'],
        ];
    }

    public function testForcesDuplicate(): void
    {
        $this->assertTrue(CustomCollageService::forcesDuplicate('2x4 Boda'));
        $this->assertTrue(CustomCollageService::forcesDuplicate('2X Boda'));
        $this->assertFalse(CustomCollageService::forcesDuplicate('Boda 2x'));
    }

    public function testBuildIdRejectsEmptySlug(): void
    {
        $this->expectException(CustomCollageException::class);
        $this->expectExceptionMessage('collage:generator:error_invalid_name');
        CustomCollageService::buildId('+++', false);
    }

    public function testListReadsBothOrientationsSortedByName(): void
    {
        $this->writeLayout('landscape', 'b', '{"name":"Zeta","layout":[]}');
        $this->writeLayout('landscape', 'a', '{"layout":[]}');
        $this->writeLayout('portrait', 'c', '{"name":"Alfa","layout":[]}');
        $this->writeLayout('landscape', 'rota', 'no json');

        $this->assertSame([
            ['orientation' => 'landscape', 'id' => 'a', 'name' => 'a'],
            ['orientation' => 'landscape', 'id' => 'b', 'name' => 'Zeta'],
            ['orientation' => 'portrait', 'id' => 'c', 'name' => 'Alfa'],
        ], $this->service()->list());
    }

    public function testListOnMissingDirectoryIsEmpty(): void
    {
        $this->assertSame([], $this->service()->list());
    }

    public function testLoadReturnsDecodedJson(): void
    {
        $this->writeLayout('landscape', 'a', '{"layout":[]}');
        $this->assertSame(['layout' => []], $this->service()->load('landscape', 'a'));
    }

    public function testLoadMissingThrowsNotFound(): void
    {
        $this->expectException(CustomCollageException::class);
        $this->expectExceptionMessage('collage:generator:error_not_found');
        $this->service()->load('landscape', 'nada');
    }

    #[DataProvider('badPathProvider')]
    public function testPathRejectsInvalidInput(string $orientation, string $id): void
    {
        $this->expectException(CustomCollageException::class);
        $this->expectExceptionMessage('collage:generator:error_invalid_request');
        $this->service()->path($orientation, $id);
    }

    public static function badPathProvider(): array
    {
        return [['landscape', '../x'], ['landscape', 'a/b'], ['diagonal', 'a'], ['landscape', ''], ['landscape', 'A']];
    }
}
