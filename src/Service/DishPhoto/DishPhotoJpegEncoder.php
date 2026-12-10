<?php

namespace App\Service\DishPhoto;

use Symfony\Component\Process\Process;

/**
 * A generated photo (often a 1–2 MB PNG) → a light JPEG: fit within 1200px
 * (never upscaled), JPEG quality about 82 (FFmpeg's mjpeg -q:v 4). FFmpeg
 * because the container has neither GD nor Imagick, and production already
 * needs FFmpeg for dish clips (ClipTranscoder).
 *
 * Also shrinks an owner's photo before "Mejorar con IA" sends it
 * ($maxSide = DishPhotoGenerator::ENHANCE_INPUT_MAX_SIDE), and every
 * owner's dish/hero photo on upload (App\Service\Upload\PhotoShrinker,
 * which passes the photo's EXIF orientation).
 *
 * Returns false on any FFmpeg failure (or FFmpeg missing), never throws:
 * DishPhotoStorage then keeps the provider's original file instead.
 */
class DishPhotoJpegEncoder
{
    private const MAX_SIDE = 1200;
    private const TIMEOUT_SECONDS = 30;

    /**
     * EXIF orientation (2–8) → the filters that turn the stored pixels the
     * way the photo is meant to be seen. 1 = already upright.
     */
    private const ORIENTATION_FILTERS = [
        1 => null,
        2 => 'hflip',
        3 => 'hflip,vflip',
        4 => 'vflip',
        5 => 'transpose=0',
        6 => 'transpose=1',
        7 => 'transpose=3',
        8 => 'transpose=2',
    ];

    /**
     * $exifOrientation null: FFmpeg's own handling (as before). 1–8: FFmpeg's
     * own rotation is turned off (-noautorotate: whether it applies EXIF to
     * a still image depends on the FFmpeg version) and the photo is turned
     * here, so the stored JPEG — which keeps no EXIF — is upright. Any other
     * value: false, nothing written.
     */
    public function encode(string $sourcePath, string $targetPath, int $maxSide = self::MAX_SIDE, ?int $exifOrientation = null): bool
    {
        if ($exifOrientation !== null && !array_key_exists($exifOrientation, self::ORIENTATION_FILTERS)) {
            return false;
        }
        $scale = sprintf("scale='min(%1\$d,iw)':'min(%1\$d,ih)':force_original_aspect_ratio=decrease", $maxSide);
        $turn = $exifOrientation !== null ? self::ORIENTATION_FILTERS[$exifOrientation] : null;

        $process = new Process([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            ...($exifOrientation !== null ? ['-noautorotate'] : []),
            '-i', $sourcePath,
            '-frames:v', '1',
            '-vf', $turn !== null ? $turn . ',' . $scale : $scale,
            '-q:v', '4',
            '-pix_fmt', 'yuvj420p',
            '-f', 'image2', '-c:v', 'mjpeg',
            $targetPath,
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (\Throwable) {
            @unlink($targetPath);

            return false;
        }

        if (!$process->isSuccessful() || !is_file($targetPath) || filesize($targetPath) === 0) {
            @unlink($targetPath);

            return false;
        }

        return true;
    }
}
