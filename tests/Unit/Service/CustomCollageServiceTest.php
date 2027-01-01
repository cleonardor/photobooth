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
            ['Boda 2x', false, 'boda-2x'],
            ['Boda 2x', true, '2x-boda-2x'],
        ];
    }

    #[DataProvider('name2xProvider')]
    public function testBuildIdRejectsNamesStartingWith2x(string $name, bool $duplicate): void
    {
        $this->expectException(CustomCollageException::class);
        $this->expectExceptionMessage('collage:generator:error_name_2x');
        CustomCollageService::buildId($name, $duplicate);
    }

    public static function name2xProvider(): array
    {
        return [['2x4 Boda', false], ['2x4 Boda', true], ['2X Boda', true], ['2×4 Boda', false], ['  2x', false]];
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

    private function assertCollageError(string $key, callable $fn, ?array $context = null): void
    {
        try {
            $fn();
        } catch (CustomCollageException $e) {
            $this->assertSame($key, $e->getTranslationKey());
            if ($context !== null) {
                $this->assertSame($context, $e->getContext());
            }
            return;
        }
        $this->fail('Expected CustomCollageException ' . $key);
    }

    private function layoutFile(string $orientation, string $id): string
    {
        return $this->dir . '/' . $orientation . '/' . $id . '.json';
    }

    public function testSaveNewWritesFileWithName(): void
    {
        $ref = $this->service()->save(['layout' => [[1], [2]]], 'Boda Ana', 'landscape', false);
        $this->assertSame(['orientation' => 'landscape', 'id' => 'boda-ana'], $ref);
        $this->assertSame('Boda Ana', $this->service()->load('landscape', 'boda-ana')['name']);
    }

    public function testSaveNewRejectsExistingNameAndReportsIt(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda Ana', 'landscape', false);
        $this->assertCollageError(
            'collage:generator:error_exists',
            fn () => $this->service()->save(['layout' => [[1]]], 'boda  ana!', 'landscape', false),
            ['name' => 'Boda Ana', 'orientation' => 'landscape']
        );
    }

    public function testSameNameInOtherOrientationIsAllowed(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda Ana', 'landscape', false);
        $this->service()->save(['layout' => [[1]]], 'Boda Ana', 'portrait', false);
        $this->assertFileExists($this->layoutFile('landscape', 'boda-ana'));
        $this->assertFileExists($this->layoutFile('portrait', 'boda-ana'));
    }

    public function testSaveExistingWithoutChangesOverwritesInPlace(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda Ana', 'landscape', false);
        $ref = $this->service()->save(['layout' => [[9], [8]]], 'Boda Ana', 'landscape', false, 'landscape', 'boda-ana');
        $this->assertSame(['orientation' => 'landscape', 'id' => 'boda-ana'], $ref);
        $this->assertSame([[9], [8]], $this->service()->load('landscape', 'boda-ana')['layout']);
    }

    public function testRenameByNameMovesFile(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda Ana', 'landscape', false);
        $ref = $this->service()->save(['layout' => [[1]]], 'Boda Ana y Luis', 'landscape', false, 'landscape', 'boda-ana');
        $this->assertSame('boda-ana-y-luis', $ref['id']);
        $this->assertFileExists($this->layoutFile('landscape', 'boda-ana-y-luis'));
        $this->assertFileDoesNotExist($this->layoutFile('landscape', 'boda-ana'));
    }

    public function testToggleDuplicateRenamesFileBothWays(): void
    {
        $this->service()->save(['layout' => [[1], [2]]], 'Boda', 'landscape', false);
        $ref = $this->service()->save(['layout' => [[1], [2]]], 'Boda', 'landscape', true, 'landscape', 'boda');
        $this->assertSame('2x-boda', $ref['id']);
        $this->assertFileDoesNotExist($this->layoutFile('landscape', 'boda'));

        $ref = $this->service()->save(['layout' => [[1], [2]]], 'Boda', 'landscape', false, 'landscape', '2x-boda');
        $this->assertSame('boda', $ref['id']);
        $this->assertFileExists($this->layoutFile('landscape', 'boda'));
        $this->assertFileDoesNotExist($this->layoutFile('landscape', '2x-boda'));
    }

    public function testChangeOrientationMovesFile(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda', 'landscape', false);
        $ref = $this->service()->save(['layout' => [[1]]], 'Boda', 'portrait', false, 'landscape', 'boda');
        $this->assertSame(['orientation' => 'portrait', 'id' => 'boda'], $ref);
        $this->assertFileExists($this->layoutFile('portrait', 'boda'));
        $this->assertFileDoesNotExist($this->layoutFile('landscape', 'boda'));
    }

    public function testRenameOntoAnotherCollageIsRejectedAndKeepsBoth(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Uno', 'landscape', false);
        $this->service()->save(['layout' => [[2]]], 'Dos', 'landscape', false);
        $this->assertCollageError(
            'collage:generator:error_exists',
            fn () => $this->service()->save(['layout' => [[1]]], 'Dos', 'landscape', false, 'landscape', 'uno'),
            ['name' => 'Dos', 'orientation' => 'landscape']
        );
        $this->assertSame([[1]], $this->service()->load('landscape', 'uno')['layout']);
        $this->assertSame([[2]], $this->service()->load('landscape', 'dos')['layout']);
    }

    public function testDuplicateWithOddImagesIsRejected(): void
    {
        $this->assertCollageError(
            'collage:generator:error_odd_images',
            fn () => $this->service()->save(['layout' => [[1], [2], [3]]], 'Tira', 'landscape', true)
        );
        $this->assertFileDoesNotExist($this->layoutFile('landscape', '2x-tira'));
    }

    public function testSaveRejectsNameStartingWith2x(): void
    {
        $this->assertCollageError(
            'collage:generator:error_name_2x',
            fn () => $this->service()->save(['layout' => [[1], [2]]], '2x Boda', 'landscape', true)
        );
        $this->assertSame([], $this->service()->list());
    }

    public function testEmptyNameIsRejected(): void
    {
        $this->assertCollageError(
            'collage:generator:error_invalid_name',
            fn () => $this->service()->save(['layout' => [[1]]], '   ', 'landscape', false)
        );
    }

    public function testDeleteRemovesFile(): void
    {
        $this->service()->save(['layout' => [[1]]], 'Boda', 'landscape', false);
        $this->service()->delete('landscape', 'boda');
        $this->assertFileDoesNotExist($this->layoutFile('landscape', 'boda'));
    }

    public function testRenameInConfigUpdatesLayoutAndEnabled(): void
    {
        $this->assertSame(
            ['layout' => '2x-boda', 'orientation' => 'landscape', 'layouts_enabled' => ['2+2-1', '2x-boda']],
            CustomCollageService::renameInConfig(['layout' => 'boda', 'orientation' => 'landscape', 'layouts_enabled' => ['2+2-1', 'boda']], 'landscape', 'boda', '2x-boda', false)
        );
    }

    public function testRenameInConfigLeavesOtherLayoutsAlone(): void
    {
        $config = ['layout' => '2+2-1', 'orientation' => 'landscape', 'layouts_enabled' => ['2+2-1']];
        $this->assertSame($config, CustomCollageService::renameInConfig($config, 'landscape', 'boda', 'boda-ana', false));
    }

    public function testRenameInConfigHandlesJsonSuffix(): void
    {
        $this->assertSame(
            ['layout' => 'boda-ana', 'orientation' => 'landscape', 'layouts_enabled' => ['boda-ana']],
            CustomCollageService::renameInConfig(['layout' => 'boda.json', 'orientation' => 'landscape', 'layouts_enabled' => ['boda.json']], 'landscape', 'boda', 'boda-ana', false)
        );
    }

    public function testRemoveFromConfig(): void
    {
        $this->assertSame(
            ['layout' => '2+2-1', 'layouts_enabled' => ['2+2-1']],
            CustomCollageService::removeFromConfig(['layout' => '2+2-1', 'layouts_enabled' => ['boda', '2+2-1']], 'boda', false)
        );
    }

    public function testRenameInOtherOrientationKeepsActiveLayout(): void
    {
        // Admin uses portrait/boda; the landscape "boda" is renamed
        $this->assertSame(
            ['layout' => 'boda', 'orientation' => 'portrait', 'layouts_enabled' => ['boda', 'boda-ana']],
            CustomCollageService::renameInConfig(['layout' => 'boda', 'orientation' => 'portrait', 'layouts_enabled' => ['boda']], 'landscape', 'boda', 'boda-ana', true)
        );
    }

    public function testRemoveKeepsEnabledWhenIdStillExistsInOtherOrientation(): void
    {
        $config = ['layout' => '2+2-1', 'layouts_enabled' => ['boda', '2+2-1']];
        $this->assertSame($config, CustomCollageService::removeFromConfig($config, 'boda', true));
    }

    public function testExistsChecksOrientation(): void
    {
        $this->writeLayout('portrait', 'boda', '{"layout":[]}');
        $this->assertTrue($this->service()->exists('portrait', 'boda'));
        $this->assertFalse($this->service()->exists('landscape', 'boda'));
    }

    public function testIsActive(): void
    {
        $config = ['layout' => 'boda', 'orientation' => 'landscape'];
        $this->assertTrue(CustomCollageService::isActive($config, 'landscape', 'boda'));
        $this->assertTrue(CustomCollageService::isActive(['layout' => 'boda.json', 'orientation' => 'landscape'], 'landscape', 'boda'));
        $this->assertFalse(CustomCollageService::isActive($config, 'portrait', 'boda'));
        $this->assertFalse(CustomCollageService::isActive($config, 'landscape', 'otro'));
    }

    public function testSaveRejectsNameOfBuiltInTemplate(): void
    {
        $templates = $this->dir . '/templates';
        @mkdir($templates . '/landscape', 0775, true);
        file_put_contents($templates . '/landscape/2x-boda.json', '{"name":"Boda de serie","layout":[]}');
        $service = new CustomCollageService($this->dir . '/layouts', $templates);

        $this->assertCollageError(
            'collage:generator:error_template_exists',
            fn () => $service->save(['layout' => [[1], [2]]], 'Boda', 'landscape', true),
            ['name' => 'Boda de serie']
        );
        $this->assertFileDoesNotExist($this->dir . '/layouts/landscape/2x-boda.json');
    }

    public function testSaveRejectsTemplateInRootFolder(): void
    {
        $templates = $this->dir . '/templates';
        @mkdir($templates, 0775, true);
        file_put_contents($templates . '/boda.json', '{"layout":[]}');
        $service = new CustomCollageService($this->dir . '/layouts', $templates);

        $this->assertCollageError(
            'collage:generator:error_template_exists',
            fn () => $service->save(['layout' => [[1], [2]]], 'Boda', 'portrait', false),
            ['name' => 'boda']
        );
    }

    public function testTemplateInOtherOrientationAlsoBlocks(): void
    {
        $templates = $this->dir . '/templates';
        @mkdir($templates . '/landscape', 0775, true);
        file_put_contents($templates . '/landscape/boda.json', '{"layout":[]}');
        $service = new CustomCollageService($this->dir . '/layouts', $templates);

        $this->assertCollageError(
            'collage:generator:error_template_exists',
            fn () => $service->save(['layout' => [[1], [2]]], 'Boda', 'portrait', false),
            ['name' => 'boda']
        );
    }

    public function testDeleteMissingThrowsNotFound(): void
    {
        $this->assertCollageError(
            'collage:generator:error_not_found',
            fn () => $this->service()->delete('landscape', 'nada')
        );
    }
}
