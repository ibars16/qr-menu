<?php

namespace App\Tests\Controller;

use App\Entity\Product;
use App\Entity\Restaurant;
use App\Service\Upload\UploadValidator;
use App\Tests\Support\AiPhotoTestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Process\Process;

/**
 * New photo uploads are stored light and upright (PhotoShrinker): dish
 * photos at most 1600 px, the hero at most 2000 px (Configuración and the
 * sign-up's step 2), never enlarged; the EXIF orientation is applied, and
 * when it can't be trusted the original is stored untouched. Logos are
 * left alone. Real requests, real FFmpeg; files in var/test-uploads (never
 * public/uploads — see TestUploadsDir). Photos are made with FFmpeg here.
 */
final class PhotoUploadShrinkTest extends WebTestCase
{
    use AiPhotoTestFixtures;

    private KernelBrowser $client;
    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->setUpAiPhoto();
        self::testUploadsDir('products', 'heroes', 'logos');
        $this->scratch = sys_get_temp_dir() . '/photo_shrink_test_' . bin2hex(random_bytes(4));
        mkdir($this->scratch);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->scratch . '/*') ?: []);
        rmdir($this->scratch);
        $this->tearDownAiPhoto();
        parent::tearDown();
    }

    public function testABigDishPhotoIsStoredAt1600PxAsJpeg(): void
    {
        $product = $this->uploadDishPhoto($this->jpeg(2400, 1800));

        self::assertResponseIsSuccessful();
        self::assertStringEndsWith('.jpg', $product->getImage());
        self::assertSame([1600, 1200, 'image/jpeg'], $this->stored('products', $product->getImage()));
        self::assertCount(1, $this->files('products'), 'the 2400 px original is gone');
    }

    public function testASmallDishPhotoIsNeverEnlargedSoItKeepsTheBlurryNotice(): void
    {
        $product = $this->uploadDishPhoto($this->jpeg(300, 225));

        self::assertResponseIsSuccessful();
        [$width, $height] = $this->stored('products', $product->getImage());
        self::assertSame([300, 225], [$width, $height]);
        // The editor measures the stored photo (SMALL_PHOTO_SIDE): still under it.
        self::assertLessThan(UploadValidator::DISH_IMAGE_SHARP_SIDE, min($width, $height));
    }

    public function testAPhotoWithOrientation6IsStoredUpright(): void
    {
        // Stored 400x200, left half red, right half blue; orientation 6 =
        // shown turned 90° clockwise: 200x400, red on top, blue below.
        $product = $this->uploadDishPhoto($this->withOrientation($this->redBlue(), 6));

        self::assertResponseIsSuccessful();
        self::assertSame([200, 400, 'image/jpeg'], $this->stored('products', $product->getImage()));
        $path = $this->productsDir() . '/' . $product->getImage();
        self::assertSame('red', $this->colourAt($path, 100, 50));
        self::assertSame('blue', $this->colourAt($path, 100, 350));
    }

    public function testAPhotoWhoseOrientationCantBeReadIsStoredUntouched(): void
    {
        $upload = $this->withOrientation($this->redBlue(), 9); // not a valid orientation
        $bytes = file_get_contents($upload);

        $product = $this->uploadDishPhoto($upload);

        self::assertResponseIsSuccessful();
        self::assertSame($bytes, file_get_contents($this->productsDir() . '/' . $product->getImage()), 'the original, byte for byte');
    }

    public function testABigHeroFromSettingsIsStoredAt2000PxAndTheLogoIsLeftAlone(): void
    {
        $restaurant = $this->restaurant();
        $this->client->loginUser($this->owner($restaurant));

        $json = $this->postSettingsImage('hero', $this->jpeg(2400, 1600));
        self::assertTrue($json['ok']);
        $hero = $this->reloadRestaurant($restaurant)->getHeroImage();
        self::assertSame('/uploads/heroes/' . $hero, $json['url']);
        self::assertSame([2000, 1333, 'image/jpeg'], $this->stored('heroes', $hero));
        self::assertCount(1, $this->files('heroes'));

        $logo = $this->jpeg(1800, 1800); // under the logo cap (2000 px), over the 1600 px dish size
        $bytes = file_get_contents($logo);
        self::assertTrue($this->postSettingsImage('logo', $logo)['ok']);
        $stored = $this->reloadRestaurant($restaurant)->getLogo();
        self::assertSame($bytes, file_get_contents(self::testUploadsDir() . '/logos/' . $stored), 'logos are not touched');
    }

    public function testABigHeroFromSignUpStep2IsStoredAt2000Px(): void
    {
        $restaurant = $this->restaurant();
        $this->client->loginUser($this->owner($restaurant));
        $token = $this->client->request('GET', '/admin/bienvenida')->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/admin/bienvenida', ['_token' => $token, 'tagline' => ''], [
            'heroImage' => $this->uploaded($this->jpeg(2400, 1600)),
        ]);

        self::assertResponseRedirects('/admin/menu');
        $hero = $this->reloadRestaurant($restaurant)->getHeroImage();
        self::assertNotNull($hero);
        self::assertSame([2000, 1333, 'image/jpeg'], $this->stored('heroes', $hero));
    }

    private function uploadDishPhoto(string $path): Product
    {
        $restaurant = $this->restaurant();
        $this->client->loginUser($this->owner($restaurant));
        $product = $this->dish($this->category($restaurant), 'Croquetas');

        $this->client->request('POST', '/admin/products/' . $product->getId() . '/image', files: [
            'image' => $this->uploaded($path),
        ]);

        $this->em = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);

        return $this->em->getRepository(Product::class)->find($product->getId());
    }

    private function postSettingsImage(string $kind, string $path): array
    {
        $token = $this->client->request('GET', '/admin/settings')->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/settings/image/' . $kind, ['_token' => $token], ['image' => $this->uploaded($path)]);

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function reloadRestaurant(Restaurant $restaurant): Restaurant
    {
        $this->em = static::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);

        return $this->em->getRepository(Restaurant::class)->find($restaurant->getId());
    }

    /** A copy, wrapped as a test upload (move() consumes its source). */
    private function uploaded(string $path): UploadedFile
    {
        $copy = $this->scratch . '/upload_' . bin2hex(random_bytes(4)) . '.jpg';
        copy($path, $copy);

        return new UploadedFile($copy, 'photo.jpg', 'image/jpeg', null, true);
    }

    private function productsDir(): string
    {
        return self::testUploadsDir() . '/products';
    }

    /** @return array{0: int, 1: int, 2: string} */
    private function stored(string $subdir, string $filename): array
    {
        $size = getimagesize(self::testUploadsDir() . '/' . $subdir . '/' . $filename);

        return [$size[0], $size[1], $size['mime']];
    }

    /** @return string[] */
    private function files(string $subdir): array
    {
        return array_values(array_diff(scandir(self::testUploadsDir() . '/' . $subdir), ['.', '..']));
    }

    private function jpeg(int $width, int $height): string
    {
        $path = $this->scratch . "/test_{$width}x{$height}.jpg";
        (new Process([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', "testsrc=size={$width}x{$height}",
            '-frames:v', '1', '-q:v', '2', $path,
        ]))->mustRun();

        return $path;
    }

    /** 400x200: left half red, right half blue. */
    private function redBlue(): string
    {
        $path = $this->scratch . '/red_blue.jpg';
        (new Process([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'color=red:s=200x200', '-f', 'lavfi', '-i', 'color=blue:s=200x200',
            '-filter_complex', 'hstack', '-frames:v', '1', '-q:v', '2', $path,
        ]))->mustRun();

        return $path;
    }

    /** The JPEG with an EXIF block (big-endian TIFF, IFD0 = Orientation only) right after SOI. */
    private function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "MM\x00\x2a" . pack('N', 8) . pack('n', 1)
            . pack('n', 0x0112) . pack('n', 3) . pack('N', 1) . pack('n', $orientation) . "\x00\x00"
            . pack('N', 0);
        $payload = "Exif\x00\x00" . $tiff;
        $bytes = file_get_contents($jpeg);
        $path = $this->scratch . "/orientation_{$orientation}.jpg";
        file_put_contents($path, substr($bytes, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($bytes, 2));

        return $path;
    }

    private function colourAt(string $path, int $x, int $y): string
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-loglevel', 'error', '-noautorotate', '-i', $path,
            '-vf', "crop=w=2:h=2:x={$x}:y={$y},format=rgb24", '-frames:v', '1', '-f', 'rawvideo', '-',
        ]);
        $process->mustRun();
        [$r, $g, $b] = array_values(unpack('C3', $process->getOutput()));

        return match (true) {
            $r > 200 && $g < 60 && $b < 60 => 'red',
            $b > 200 && $r < 60 && $g < 60 => 'blue',
            default => "rgb({$r},{$g},{$b})",
        };
    }
}
