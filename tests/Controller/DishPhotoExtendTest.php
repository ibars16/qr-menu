<?php

namespace App\Tests\Controller;

use App\Entity\Product;
use App\Entity\Restaurant;
use App\Entity\User;
use App\Service\DishPhoto\DishImageFailure;
use App\Tests\Support\AiPhotoTestFixtures;
use App\Tests\Support\FakeDishImageGenerator;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Process\Process;

/**
 * "Ajustar a horizontal con IA" (DishPhotoController::extend()): the
 * owner's vertical/square photo widened at the sides to 4:3, with
 * everything "Mejorar con IA" has — quota, brakes, "Volver a la original"
 * — and its own instruction and refusal message. Plus where vertical
 * photos are pointed out: the editor's notice and Carta's "Foto vertical".
 * Fake AI (FakeDishImageGenerator); files in var/test-uploads.
 */
final class DishPhotoExtendTest extends WebTestCase
{
    use AiPhotoTestFixtures;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->setUpAiPhoto();
    }

    protected function tearDown(): void
    {
        $this->tearDownAiPhoto();
        parent::tearDown();
    }

    private function extend(Product $product): array
    {
        $this->client->request('POST', '/admin/products/' . $product->getId() . '/ai-photo/extend');

        return json_decode($this->client->getResponse()->getContent(), true) ?? [];
    }

    /** A dish with an owner's photo of the given size (JPEG made with FFmpeg). */
    private function dishWithPhoto(int $width, int $height, string $name = 'Tarta', ?Restaurant $restaurant = null): Product
    {
        $restaurant ??= $this->restaurant();
        $filename = 'own-' . bin2hex(random_bytes(4)) . '.jpg';
        (new Process([
            'ffmpeg', '-nostdin', '-y', '-loglevel', 'error',
            '-f', 'lavfi', '-i', "testsrc=size={$width}x{$height}",
            '-frames:v', '1', '-q:v', '3', $this->productsDir() . '/' . $filename,
        ]))->mustRun();

        return $this->dish($this->category($restaurant), $name, $filename);
    }

    private function staff(Restaurant $restaurant): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('extend-staff-test-' . uniqid() . '@example.test');
        $user->setPassword($hasher->hashPassword($user, 'irrelevant-password-1'));
        $user->setRoles([User::ROLE_STAFF]);
        $user->setRestaurant($restaurant);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function retouchKind(Product $product): ?string
    {
        $this->client->request('GET', '/admin/products/' . $product->getId());

        return json_decode($this->client->getResponse()->getContent(), true)['retouch'];
    }

    public function testWidensTheVerticalPhotoAndKeepsTheOriginalAside(): void
    {
        $product = $this->dishWithPhoto(600, 900);
        $restaurant = $product->getCategory()->getRestaurant();
        $original = $product->getImage();
        $this->client->loginUser($this->owner($restaurant));

        $data = $this->extend($product);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $data['trialRemaining'], 'counts like any AI photo');
        self::assertSame(1, $this->aiPhotoCount($restaurant));
        self::assertSame(Product::IMAGE_SOURCE_AI_EDIT, $data['imageSource']);
        self::assertTrue($data['canRevert']);

        // Its own strict instruction, the photo as it is, landscape 4:3.
        $prompt = FakeDishImageGenerator::$prompts[0];
        self::assertStringContainsString('extending it ONLY at the left and right sides', $prompt);
        self::assertStringContainsString('Do not change, move, crop or retouch the dish', $prompt);
        self::assertStringContainsString('Do not change its light, colors', $prompt);
        self::assertStringNotContainsString('stone surface', $prompt, 'not "Mejorar"\'s new background');
        self::assertStringNotContainsString('Tarta', $prompt, 'no dish name');
        $sent = FakeDishImageGenerator::$edits[0];
        self::assertSame('4:3', $sent['aspectRatio']);
        $size = getimagesizefromstring($sent['bytes']);
        self::assertSame([600, 900], [$size[0], $size[1]], 'the vertical photo, never enlarged');

        $product = $this->reload($product);
        self::assertSame($data['image'], $product->getImage());
        self::assertFileDoesNotExist($this->productsDir() . '/' . $original);
        self::assertSame('extend', $this->retouchKind($product), '"Otra" in the editor widens again');
    }

    public function testOtraWidensAgainFromTheOriginalAndBackToTheOriginal(): void
    {
        $product = $this->dishWithPhoto(600, 900);
        $restaurant = $product->getCategory()->getRestaurant();
        $originalBytes = file_get_contents($this->productsDir() . '/' . $product->getImage());
        $this->client->loginUser($this->owner($restaurant));

        $this->extend($product);
        $second = $this->extend($this->reload($product));
        self::assertResponseIsSuccessful();
        $size = getimagesizefromstring(FakeDishImageGenerator::$edits[1]['bytes']);
        self::assertSame([600, 900], [$size[0], $size[1]], 'from the kept original, not the widened photo');

        $this->client->request('POST', '/admin/products/' . $product->getId() . '/image/original');
        self::assertResponseIsSuccessful();
        $product = $this->reload($product);
        self::assertNull($product->getImageSource());
        self::assertNotSame($second['image'], $product->getImage());
        self::assertSame($originalBytes, file_get_contents($this->productsDir() . '/' . $product->getImage()));
    }

    public function testAnEnhancedLandscapePhotoStaysAnEnhanceForOtra(): void
    {
        $product = $this->dishWithPhoto(900, 600);
        $this->client->loginUser($this->owner($product->getCategory()->getRestaurant()));

        $this->client->request('POST', '/admin/products/' . $product->getId() . '/ai-photo/enhance');
        self::assertResponseIsSuccessful();

        self::assertSame('enhance', $this->retouchKind($this->reload($product)));
        $restaurant = $this->em->find(Restaurant::class, $product->getCategory()->getRestaurant()->getId());
        self::assertNull($this->retouchKind($this->dishWithPhoto(600, 900, 'Otra', $restaurant)), 'nothing kept, nothing to say');
    }

    public function testThePaidMonthlyLimitAppliesToo(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $product = $this->dishWithPhoto(600, 900, 'Tarta', $restaurant);
        $this->client->loginUser($this->owner($restaurant));
        $this->useUpMonth($restaurant);

        $data = $this->extend($product);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('monthly_limit', $data['reason']);
        self::assertSame(self::monthlyLimitMessage(), $data['error']);
        self::assertSame([], FakeDishImageGenerator::$edits);
    }

    public function testTheTrialLimitAppliesToo(): void
    {
        $product = $this->dishWithPhoto(600, 900);
        $restaurant = $product->getCategory()->getRestaurant();
        $this->client->loginUser($this->owner($restaurant));
        $this->em->getConnection()->executeStatement('UPDATE restaurant SET ai_photo_count = 2 WHERE id = ?', [$restaurant->getId()]);

        $data = $this->extend($product);

        self::assertResponseStatusCodeSame(402);
        self::assertSame('trial_limit', $data['reason']);
        self::assertSame([], FakeDishImageGenerator::$edits);
    }

    public function testARefusalHasItsOwnMessageAndIsGivenBack(): void
    {
        $product = $this->dishWithPhoto(600, 900);
        $restaurant = $product->getCategory()->getRestaurant();
        $this->client->loginUser($this->owner($restaurant));

        FakeDishImageGenerator::willFail(DishImageFailure::Refused);
        $data = $this->extend($product);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('extend_refused', $data['reason']);
        self::assertSame('No hemos podido ajustar esta foto. Prueba con otra foto del plato.', $data['error']);
        self::assertSame(0, $this->aiPhotoCount($restaurant));
        self::assertNull($this->reload($product)->getImageSource(), 'the photo is untouched');
    }

    public function testOnlyTheOwnersOwnPhotoOfTheirOwnRestaurant(): void
    {
        $restaurant = $this->restaurant();
        $other = $this->dishWithPhoto(600, 900, 'Ajena');
        $generated = $this->dish($this->category($restaurant), 'Generada', 'x.png');
        $generated->setImageSource(Product::IMAGE_SOURCE_AI);
        $this->em->flush();
        $this->client->loginUser($this->owner($restaurant));

        $this->extend($other);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('no_owner_photo', $this->extend($generated)['reason']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame([], FakeDishImageGenerator::$edits);
    }

    public function testStaffSeeTheNoticeButCannotWiden(): void
    {
        $restaurant = $this->restaurant(paid: true);
        $product = $this->dishWithPhoto(600, 900, 'Tarta', $restaurant);
        $this->client->loginUser($this->staff($restaurant));
        $this->em->clear();

        // The editor is on the page twice (desktop modal, mobile sheet).
        $crawler = $this->client->request('GET', '/admin/menu');
        self::assertCount(2, $crawler->filter('.photo-vertical-notice'));
        self::assertCount(0, $crawler->filter('.ai-extend-btn'));

        $this->extend($product);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], FakeDishImageGenerator::$prompts);
    }

    public function testTheEditorHasTheVerticalNoticeWithItsButton(): void
    {
        $product = $this->dishWithPhoto(600, 900);
        $this->client->loginUser($this->owner($product->getCategory()->getRestaurant()));
        $this->em->clear();

        $crawler = $this->client->request('GET', '/admin/menu');
        $notice = $crawler->filter('.photo-vertical-notice')->first();
        self::assertNotNull($notice->attr('hidden'), 'hidden until the browser measures the photo');
        self::assertSame('Esta foto es vertical y en la carta se verá con bordes a los lados.', trim($notice->filter('.photo-small-notice-text')->text()));
        self::assertSame('Ajustar a horizontal con IA', trim($notice->filter('.ai-extend-btn')->text()));
        self::assertSame("AiPhoto.enhance('extend')", $notice->filter('.ai-extend-btn')->attr('onclick'));

        // Without the image key: the notice stays, no button in it.
        $this->withoutImageKey();
        $crawler = $this->client->request('GET', '/admin/menu');
        self::assertCount(2, $crawler->filter('.photo-vertical-notice'), 'desktop modal and mobile sheet');
        self::assertCount(0, $crawler->filter('.ai-extend-btn'));
    }

    public function testCartaMarksOnlyItsVerticalAndSquarePhotos(): void
    {
        $restaurant = $this->restaurant();
        $vertical = $this->dishWithPhoto(600, 900, 'Vertical', $restaurant);
        $square = $this->dishWithPhoto(700, 700, 'Cuadrada', $restaurant);
        $landscape = $this->dishWithPhoto(900, 600, 'Horizontal', $restaurant);
        $clip = $this->dishWithPhoto(600, 900, 'Con clip', $restaurant);
        $clip->setVideoClip('clip.mp4');
        $this->em->flush();
        $this->dishWithPhoto(600, 900, 'De otro restaurante');
        $this->client->loginUser($this->owner($restaurant));
        $this->em->clear();

        $crawler = $this->client->request('GET', '/admin/menu');

        $badged = $crawler->filter('.product-row')->reduce(fn ($row) => $row->filter('.vertical-photo-badge')->count() > 0)
            ->each(fn ($row) => (int) $row->attr('data-id'));
        sort($badged);
        self::assertSame([$vertical->getId(), $square->getId()], $badged, 'not the landscape one, nor a clip, nor another restaurant\'s');
        self::assertSame('Foto vertical', trim($crawler->filter('.vertical-photo-badge')->first()->text()));
        self::assertNotContains($landscape->getId(), $badged);
    }
}
