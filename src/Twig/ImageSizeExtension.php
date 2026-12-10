<?php

namespace App\Twig;

use App\Service\Upload\PhotoShrinker;
use Symfony\Contracts\Cache\CacheInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * image_size('heroes/<file>') → ['width' => …, 'height' => …] read from the
 * uploaded file itself, or null when it can't be read (missing, not an
 * image) — callers then render exactly as they would without it.
 *
 * getimagesize() only parses the file header (no GD needed, none here) and
 * the result is cached keyed by path + mtime: uploads get a fresh random
 * name, so an entry never goes stale in practice, and a replaced file
 * changes its mtime anyway. EXIF orientation is deliberately ignored — a
 * rotated phone photo just reports its stored (unrotated) size.
 *
 * image_aspect_ratio('products/<file>') → width / height as the photo is
 * SHOWN (browsers apply the EXIF orientation to an <img>, so 5–8 swap the
 * sides), or null when it can't be read. Used by the menu's dish cards and
 * detail sheet to show a vertical/square photo whole. Cached the same way.
 *
 * The path is relative to app.uploads_dir and can't leave it.
 */
class ImageSizeExtension extends AbstractExtension
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string $uploadsDir,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('image_size', [$this, 'imageSize']),
            new TwigFunction('image_aspect_ratio', [$this, 'imageAspectRatio']),
        ];
    }

    public function imageAspectRatio(string $path): ?float
    {
        $file = $this->uploadedFile($path);
        $mtime = $file === null ? false : @filemtime($file);
        if ($mtime === false) {
            return null;
        }

        return $this->cache->get('image_aspect_ratio.' . md5($file . '|' . $mtime), static function () use ($file): ?float {
            $size = @getimagesize($file);
            if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
                return null;
            }
            // Unreadable orientation → as stored (what a browser does with a broken EXIF block).
            $orientation = PhotoShrinker::orientation($file, (string) ($size['mime'] ?? '')) ?? 1;
            [$width, $height] = $orientation >= 5 ? [$size[1], $size[0]] : [$size[0], $size[1]];

            return round($width / $height, 4);
        });
    }

    private function uploadedFile(string $path): ?string
    {
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        return $this->uploadsDir . '/' . ltrim($path, '/');
    }

    /** @return array{width: int, height: int}|null */
    public function imageSize(string $path): ?array
    {
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $file = $this->uploadsDir . '/' . ltrim($path, '/');
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return null;
        }

        return $this->cache->get('image_size.' . md5($file . '|' . $mtime), static function () use ($file): ?array {
            $size = @getimagesize($file);
            if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
                return null;
            }

            return ['width' => $size[0], 'height' => $size[1]];
        });
    }
}
