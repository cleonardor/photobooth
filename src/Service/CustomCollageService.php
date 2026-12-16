<?php

namespace Photobooth\Service;

use Photobooth\Exception\CustomCollageException;

/**
 * Stores custom collage layouts created with the collage generator
 * in <layoutsDir>/<orientation>/<id>.json.
 */
final class CustomCollageService
{
    public const ORIENTATIONS = ['landscape', 'portrait'];

    /**
     * @param string $layoutsDir   absolute path of private/collage/layouts
     * @param string|null $templatesDir absolute path of template/collage; custom ids must not
     *                                  shadow a built-in template (Photobooth looks in private first)
     */
    public function __construct(private string $layoutsDir, private ?string $templatesDir = null)
    {
    }

    public static function slugify(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if ($ascii === false) {
            $ascii = $name;
        }
        $slug = (string) preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii));

        return trim($slug, '-');
    }

    public static function forcesDuplicate(string $name): bool
    {
        return str_starts_with(self::slugify($name), '2x');
    }

    public static function buildId(string $name, bool $duplicate): string
    {
        $slug = self::slugify($name);
        if ($slug === '') {
            throw new CustomCollageException('collage:generator:error_invalid_name');
        }
        if (str_starts_with($slug, '2x') || !$duplicate) {
            return $slug;
        }

        return '2x-' . $slug;
    }

    public function path(string $orientation, string $id): string
    {
        if (!in_array($orientation, self::ORIENTATIONS, true) || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $id)) {
            throw new CustomCollageException('collage:generator:error_invalid_request');
        }

        return $this->layoutsDir . DIRECTORY_SEPARATOR . $orientation . DIRECTORY_SEPARATOR . $id . '.json';
    }

    /**
     * @return array<int, array{orientation: string, id: string, name: string}>
     */
    public function list(): array
    {
        $result = [];
        foreach (self::ORIENTATIONS as $orientation) {
            $entries = [];
            foreach (glob($this->layoutsDir . DIRECTORY_SEPARATOR . $orientation . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                $data = json_decode((string) file_get_contents($file), true);
                if (!is_array($data)) {
                    continue;
                }
                $id = pathinfo($file, PATHINFO_FILENAME);
                $name = isset($data['name']) && is_string($data['name']) && $data['name'] !== '' ? $data['name'] : $id;
                $entries[] = ['orientation' => $orientation, 'id' => $id, 'name' => $name];
            }
            usort($entries, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            array_push($result, ...$entries);
        }

        return $result;
    }

    public function load(string $orientation, string $id): array
    {
        $path = $this->path($orientation, $id);
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (!is_array($data)) {
            throw new CustomCollageException('collage:generator:error_not_found');
        }

        return $data;
    }

    /**
     * Saves a collage. With an original (orientation + id) it is overwritten, or
     * moved when the name, the duplicate option or the orientation changed.
     *
     * @return array{orientation: string, id: string}
     */
    public function save(
        array $collage,
        string $name,
        string $orientation,
        bool $duplicate,
        ?string $originalOrientation = null,
        ?string $originalId = null
    ): array {
        $name = trim($name);
        if ($name === '') {
            throw new CustomCollageException('collage:generator:error_invalid_name');
        }
        $duplicate = $duplicate || self::forcesDuplicate($name);
        $layout = $collage['layout'] ?? [];
        if ($duplicate && (!is_array($layout) || count($layout) === 0 || count($layout) % 2 !== 0)) {
            throw new CustomCollageException('collage:generator:error_odd_images');
        }

        $id = self::buildId($name, $duplicate);
        $target = $this->path($orientation, $id);
        $original = null;
        if ($originalId !== null) {
            $original = $this->path((string) $originalOrientation, $originalId);
            if (!is_file($original)) {
                throw new CustomCollageException('collage:generator:error_not_found');
            }
        }

        $this->assertNotTemplate($id);

        if (is_file($target) && $target !== $original) {
            $existing = json_decode((string) file_get_contents($target), true);
            $existingName = is_array($existing) && !empty($existing['name']) && is_string($existing['name']) ? $existing['name'] : $id;
            throw new CustomCollageException('collage:generator:error_exists', ['name' => $existingName, 'orientation' => $orientation]);
        }

        $directory = dirname($target);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $collage['name'] = $name;
        $json = json_encode($collage, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || @file_put_contents($target, $json) === false) {
            throw new CustomCollageException('collage:generator:configuration_saving_error');
        }

        if ($original !== null && $original !== $target) {
            unlink($original);
        }

        return ['orientation' => $orientation, 'id' => $id];
    }

    private static function sameLayout(mixed $value, string $id): bool
    {
        return is_string($value) && ($value === $id || $value === $id . '.json');
    }

    /**
     * Points the admin collage config at a renamed collage.
     * collage.layout follows only when Admin uses the orientation the collage came from.
     * If a collage with the old id still exists in another orientation, the old
     * layouts_enabled entry is kept and the new id is added next to it.
     */
    public static function renameInConfig(array $collageConfig, string $oldOrientation, string $oldId, string $newId, bool $oldIdStillExists): array
    {
        if (self::sameLayout($collageConfig['layout'] ?? null, $oldId) && ($collageConfig['orientation'] ?? null) === $oldOrientation) {
            $collageConfig['layout'] = $newId;
        }
        if (isset($collageConfig['layouts_enabled']) && is_array($collageConfig['layouts_enabled'])) {
            $enabled = $collageConfig['layouts_enabled'];
            $wasEnabled = count(array_filter($enabled, static fn ($layout) => self::sameLayout($layout, $oldId))) > 0;
            if ($wasEnabled && $oldIdStillExists) {
                if (!in_array($newId, $enabled, true)) {
                    $enabled[] = $newId;
                }
            } elseif ($wasEnabled) {
                $enabled = array_map(static fn ($layout) => self::sameLayout($layout, $oldId) ? $newId : $layout, $enabled);
            }
            $collageConfig['layouts_enabled'] = $enabled;
        }

        return $collageConfig;
    }

    /**
     * Removes a deleted collage from layouts_enabled, unless a collage with the same id
     * still exists in another orientation.
     */
    public static function removeFromConfig(array $collageConfig, string $id, bool $idStillExists): array
    {
        if (!$idStillExists && isset($collageConfig['layouts_enabled']) && is_array($collageConfig['layouts_enabled'])) {
            $collageConfig['layouts_enabled'] = array_values(array_filter(
                $collageConfig['layouts_enabled'],
                static fn ($layout) => !self::sameLayout($layout, $id)
            ));
        }

        return $collageConfig;
    }

    public function exists(string $orientation, string $id): bool
    {
        return is_file($this->path($orientation, $id));
    }

    public function existsInAnyOrientation(string $id): bool
    {
        foreach (self::ORIENTATIONS as $orientation) {
            if ($this->exists($orientation, $id)) {
                return true;
            }
        }

        return false;
    }

    public static function isActive(array $collageConfig, string $orientation, string $id): bool
    {
        return self::sameLayout($collageConfig['layout'] ?? null, $id)
            && ($collageConfig['orientation'] ?? null) === $orientation;
    }

    private function assertNotTemplate(string $id): void
    {
        if ($this->templatesDir === null) {
            return;
        }
        $candidates = [$this->templatesDir . DIRECTORY_SEPARATOR . $id . '.json'];
        foreach (self::ORIENTATIONS as $orientation) {
            $candidates[] = $this->templatesDir . DIRECTORY_SEPARATOR . $orientation . DIRECTORY_SEPARATOR . $id . '.json';
        }
        foreach ($candidates as $candidate) {
            if (!is_file($candidate)) {
                continue;
            }
            $template = json_decode((string) file_get_contents($candidate), true);
            $name = is_array($template) && !empty($template['name']) && is_string($template['name']) ? $template['name'] : $id;
            throw new CustomCollageException('collage:generator:error_template_exists', ['name' => $name]);
        }
    }

    public function delete(string $orientation, string $id): void
    {
        $path = $this->path($orientation, $id);
        if (!is_file($path)) {
            throw new CustomCollageException('collage:generator:error_not_found');
        }
        unlink($path);
    }
}
