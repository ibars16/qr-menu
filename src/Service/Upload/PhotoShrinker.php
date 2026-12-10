<?php

namespace App\Service\Upload;

use App\Service\DishPhoto\DishPhotoJpegEncoder;

/**
 * An owner's photo, just stored by an upload, made light for the diners
 * who download it: a JPEG no bigger than $maxSide on its longer side
 * (never enlarged), upright. Dish photos (MenuAdminController,
 * DISH_MAX_SIDE) and hero photos (Configuración and the sign-up's step 2,
 * HERO_MAX_SIDE); logos are left alone.
 *
 * Never makes an upload fail: whenever anything is in doubt the original
 * file stays exactly as it was stored, and its name is returned —
 * - its EXIF orientation can't be read (a malformed EXIF block, an
 *   orientation outside 1–8, a PNG/WebP carrying EXIF at all);
 * - FFmpeg fails (DishPhotoJpegEncoder returns false), or what it wrote
 *   isn't a readable image;
 * - nothing would be gained: an upright photo already small enough whose
 *   JPEG comes out no lighter.
 * Otherwise the new JPEG (a new random name, .jpg) replaces it and the
 * original is deleted — only once the new file has been checked.
 *
 * The orientation is read here from the file's own bytes (no exif
 * extension in the container) and the photo is turned by the encoder, so
 * the stored JPEG (which keeps no EXIF) shows the right way up everywhere.
 */
class PhotoShrinker
{
    public const DISH_MAX_SIDE = 1600;
    public const HERO_MAX_SIDE = 2000;

    public function __construct(private readonly DishPhotoJpegEncoder $encoder)
    {
    }

    /** @return string the filename now stored in $dir: the new JPEG's, or $filename untouched */
    public function shrink(string $dir, string $filename, int $maxSide): string
    {
        $source = $dir . '/' . $filename;
        $size = @getimagesize($source);
        if ($size === false) {
            return $filename;
        }
        $orientation = self::orientation($source, (string) ($size['mime'] ?? ''));
        if ($orientation === null) {
            return $filename;
        }

        $newFilename = bin2hex(random_bytes(16)) . '.jpg';
        $target = $dir . '/' . $newFilename;
        if (!$this->encoder->encode($source, $target, $maxSide, $orientation)) {
            @unlink($target);

            return $filename;
        }

        $newSize = @getimagesize($target);
        $fits = $newSize !== false && ($newSize['mime'] ?? '') === 'image/jpeg' && max($newSize[0], $newSize[1]) <= $maxSide;
        $unchanged = $orientation === 1 && $newSize !== false && [$newSize[0], $newSize[1]] === [$size[0], $size[1]];
        if (!$fits || ($unchanged && filesize($target) >= filesize($source))) {
            @unlink($target);

            return $filename;
        }

        @unlink($source);

        return $newFilename;
    }

    /**
     * [width, height] as the photo is SHOWN — browsers apply the EXIF
     * orientation, so 5–8 swap the sides; an unreadable one counts as
     * none, as a browser does. Null when it isn't a readable image.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function displayedSize(string $path): ?array
    {
        $size = @getimagesize($path);
        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }
        $orientation = self::orientation($path, (string) ($size['mime'] ?? '')) ?? 1;

        return $orientation >= 5 ? [$size[1], $size[0]] : [$size[0], $size[1]];
    }

    /**
     * The photo's EXIF orientation: 1 when it has none (or no EXIF at all),
     * null when it can't be trusted — see the class docblock.
     */
    public static function orientation(string $path, string $mime): ?int
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return null;
        }

        return match ($mime) {
            'image/jpeg' => self::jpegOrientation($bytes),
            // EXIF in a PNG (eXIf chunk) or WebP (EXIF chunk) is rare: not read, so not trusted.
            'image/png' => str_contains($bytes, 'eXIf') ? null : 1,
            'image/webp' => str_contains($bytes, 'EXIF') ? null : 1,
            default => null,
        };
    }

    private static function jpegOrientation(string $bytes): ?int
    {
        $length = strlen($bytes);
        if ($length < 4 || substr($bytes, 0, 2) !== "\xFF\xD8") {
            return null;
        }

        $pos = 2;
        while ($pos + 4 <= $length) {
            if ($bytes[$pos] !== "\xFF") {
                return null;
            }
            $marker = ord($bytes[$pos + 1]);
            if ($marker === 0xFF) { // fill byte
                ++$pos;
                continue;
            }
            if ($marker === 0xDA || $marker === 0xD9) { // image data / end: no EXIF before it
                return 1;
            }
            $segment = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($segment < 2 || $pos + 2 + $segment > $length) {
                return null;
            }
            if ($marker === 0xE1 && substr($bytes, $pos + 4, 6) === "Exif\x00\x00") {
                return self::tiffOrientation(substr($bytes, $pos + 10, $segment - 8));
            }
            $pos += 2 + $segment;
        }

        return null;
    }

    /** IFD0's Orientation tag (0x0112) in a TIFF block; 1 when absent, null when malformed. */
    private static function tiffOrientation(string $tiff): ?int
    {
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return null;
        }
        $short = static fn (int $at): ?int => $at + 2 <= strlen($tiff) ? unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1] : null;
        $long = static fn (int $at): ?int => $at + 4 <= strlen($tiff) ? unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1] : null;

        if ($short(2) !== 42) {
            return null;
        }
        $ifd = $long(4);
        $count = $ifd === null ? null : $short($ifd);
        if ($count === null) {
            return null;
        }

        for ($i = 0; $i < $count; ++$i) {
            $entry = $ifd + 2 + $i * 12;
            $tag = $short($entry);
            if ($tag === null) {
                return null;
            }
            if ($tag !== 0x0112) {
                continue;
            }
            // Type SHORT, one value, in the entry itself.
            if ($short($entry + 2) !== 3 || $long($entry + 4) !== 1) {
                return null;
            }
            $value = $short($entry + 8);

            return $value !== null && $value >= 1 && $value <= 8 ? $value : null;
        }

        return 1;
    }
}
