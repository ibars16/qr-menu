<?php

namespace App\Tests\Controller;

use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Enum\MenuImportBatchStatus;
use App\Service\MenuImportPipeline;
use App\Tests\Support\AiPhotoTestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An import that started once the restaurant could no longer use the AI
 * (MenuImportPipeline::AI_BLOCKED_ERROR: nothing was read, its pages still
 * pending) ends on the failure screen with admin_base's "ai_blocked" text
 * and a button to the billing page — never "check your photos" nor
 * "Intentar de nuevo", nor the internal error message.
 */
final class MenuImportAiBlockedScreenTest extends WebTestCase
{
    use AiPhotoTestFixtures;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient(server: ['HTTP_ACCEPT_LANGUAGE' => 'es']);
        $this->client->disableReboot();
        $this->setUpAiPhoto();
    }

    protected function tearDown(): void
    {
        $this->tearDownAiPhoto();
        parent::tearDown();
    }

    public function testAiBlockedImportAsksForAPlan(): void
    {
        $crawler = $this->completeScreen(MenuImportPipeline::AI_BLOCKED_ERROR);

        self::assertSame('No pudimos leer tu menú', trim($crawler->filter('.import-complete-title')->text()));
        self::assertSame(
            'Tu suscripción no está activa. Elige un plan para seguir usando la IA.',
            trim($crawler->filter('.import-complete-sub')->text()),
        );
        $button = $crawler->filter('a.btn-primary[href="/admin/billing"]');
        self::assertCount(1, $button);
        self::assertSame('Elegir plan', trim($button->text()));
        self::assertCount(0, $crawler->filter('a.btn-primary[href="/admin/menu/import"]'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Intentar de nuevo', $html);
        self::assertStringNotContainsString('AI not allowed', $html);
    }

    public function testAnyOtherFailureStillOffersTryAgain(): void
    {
        $crawler = $this->completeScreen('No page in this batch finished extraction successfully — nothing to assemble.');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Intentar de nuevo', $html);
        self::assertStringNotContainsString('Tu suscripción no está activa', $html);
        self::assertCount(1, $crawler->filter('a[href="/admin/menu/import"].btn-primary'));
    }

    private function completeScreen(string $errorMessage): \Symfony\Component\DomCrawler\Crawler
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $batch = new MenuImportBatch($restaurant);
        $batch->setStatus(MenuImportBatchStatus::FAILED);
        $batch->setErrorMessage($errorMessage);
        $this->em->persist($batch);
        $page = new MenuImportPage($batch, 'test.jpg', 0, hash('sha256', uniqid('', true)));
        $this->em->persist($page);
        $batch->addPage($page);
        $this->em->flush();

        $this->client->loginUser($owner);
        $crawler = $this->client->request('GET', '/admin/menu/import/' . $batch->getId() . '/complete');
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
