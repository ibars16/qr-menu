<?php

namespace App\Tests\Controller;

use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Enum\MenuImportBatchStatus;
use App\Enum\MenuImportPageStatus;
use App\Service\MenuImportStaleGuard;
use App\Tests\Support\AiPhotoTestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Psr\Log\NullLogger;

/**
 * A dead import (MenuImportStaleGuard) ends the owner's status screen on
 * the usual failure screen, with the existing "try again in a few minutes"
 * text — never the internal "Stalled…" message. Fake clock.
 */
final class MenuImportStalledScreenTest extends WebTestCase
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

    public function testDeadImportEndsOnTheTryAgainScreen(): void
    {
        $restaurant = $this->restaurant();
        $owner = $this->owner($restaurant);
        $batch = new MenuImportBatch($restaurant);
        $batch->setStatus(MenuImportBatchStatus::PROCESSING);
        $this->em->persist($batch);
        $page = new MenuImportPage($batch, 'test.jpg', 0, hash('sha256', uniqid('', true)));
        $page->setStatus(MenuImportPageStatus::ANALYZING);
        $this->em->persist($page);
        $batch->addPage($page);
        $this->em->flush();

        // 16 minutes later, nothing has moved.
        $clock = new MockClock($batch->getCreatedAt()->modify('+16 minutes'));
        static::getContainer()->set(MenuImportStaleGuard::class, new MenuImportStaleGuard($this->em, $clock, new NullLogger()));

        $this->client->loginUser($owner);
        $this->client->request('GET', '/admin/menu/import/' . $batch->getId() . '/status');
        self::assertResponseIsSuccessful();
        $status = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('failed', $status['batchStatus']);
        self::assertTrue($status['terminal'], 'the polling screen moves on');

        $crawler = $this->client->request('GET', '/admin/menu/import/' . $batch->getId() . '/complete');
        self::assertResponseIsSuccessful();
        self::assertSame('No pudimos leer tu menú', trim($crawler->filter('.import-complete-title')->text()));
        self::assertSame(
            'El servicio de lectura de menús está saturado en este momento. Tu carta está bien: inténtalo de nuevo en unos minutos.',
            trim($crawler->filter('.import-complete-sub')->text()),
        );
        self::assertStringNotContainsStringIgnoringCase('stalled', (string) $this->client->getResponse()->getContent());
    }
}
