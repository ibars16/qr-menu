<?php

namespace App\Tests\Service\Upload;

use App\Service\DishPhoto\DishPhotoJpegEncoder;
use App\Service\Upload\PhotoShrinker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * PhotoShrinker never makes an upload fail: when the encoder fails, or
 * writes something that isn't a fitting JPEG, the original stays exactly
 * as it was and nothing new is left on disk. Files in
 * var/test-uploads/photo-shrinker (never public/uploads).
 */
final class PhotoShrinkerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = dirname(__DIR__, 3) . '/var/test-uploads/photo-shrinker';
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0755, true);
        }
        (new Process([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'testsrc=size=2400x1800',
            '-frames:v', '1', '-q:v', '2', $this->dir . '/original.jpg',
        ]))->mustRun();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testABrokenEncoderLeavesTheOriginalStored(): void
    {
        $encoder = $this->createStub(DishPhotoJpegEncoder::class);
        $encoder->method('encode')->willReturnCallback(static function (string $source, string $target): bool {
            file_put_contents($target, 'half-written');

            return false;
        });
        $bytes = file_get_contents($this->dir . '/original.jpg');

        $stored = (new PhotoShrinker($encoder))->shrink($this->dir, 'original.jpg', PhotoShrinker::DISH_MAX_SIDE);

        self::assertSame('original.jpg', $stored);
        self::assertSame($bytes, file_get_contents($this->dir . '/original.jpg'));
        self::assertSame(['original.jpg'], $this->files(), 'nothing new left behind');
    }

    public function testAnEncoderThatWritesNoImageLeavesTheOriginalStored(): void
    {
        $encoder = $this->createStub(DishPhotoJpegEncoder::class);
        $encoder->method('encode')->willReturnCallback(static function (string $source, string $target): bool {
            file_put_contents($target, 'not an image');

            return true;
        });

        $stored = (new PhotoShrinker($encoder))->shrink($this->dir, 'original.jpg', PhotoShrinker::DISH_MAX_SIDE);

        self::assertSame('original.jpg', $stored);
        self::assertSame(['original.jpg'], $this->files());
    }

    public function testTheRealEncoderShrinksAndRemovesTheOriginal(): void
    {
        $stored = (new PhotoShrinker(new DishPhotoJpegEncoder()))->shrink($this->dir, 'original.jpg', PhotoShrinker::DISH_MAX_SIDE);

        self::assertNotSame('original.jpg', $stored);
        self::assertSame([$stored], $this->files());
        self::assertSame([1600, 1200], array_slice(getimagesize($this->dir . '/' . $stored), 0, 2));
    }

    public function testOrientationReading(): void
    {
        self::assertSame(1, PhotoShrinker::orientation($this->dir . '/original.jpg', 'image/jpeg'), 'no EXIF = upright');
        self::assertNull(PhotoShrinker::orientation($this->dir . '/original.jpg', 'image/gif'));
        file_put_contents($this->dir . '/broken.jpg', "\xFF\xD8\xFF\xE1\x00\x40Exif\x00\x00MM");
        self::assertNull(PhotoShrinker::orientation($this->dir . '/broken.jpg', 'image/jpeg'), 'a cut EXIF block is not trusted');
    }

    /** @return string[] */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->dir), ['.', '..']));
    }
}
