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

    public function __construct(private string $layoutsDir)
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
}
