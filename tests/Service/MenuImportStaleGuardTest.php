<?php

namespace App\Tests\Service;

use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Enum\MenuImportBatchStatus;
use App\Enum\MenuImportPageStatus;
use App\Service\MenuImportAssembler;
use App\Service\MenuImportStaleGuard;
use App\Service\MenuLanguageChanger;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * An import whose background process died (or never started) is failed
 * after 15 minutes without progress (MenuImportStaleGuard), so it no longer
 * blocks the main-language change; one still progressing is left alone;
 * a late process never overwrites the failure (MenuImportAssembler).
 * Fake clock; no AI is called (the extraction step isn't run).
 * Each test runs in a rolled-back transaction.
 */
final class MenuImportStaleGuardTest extends KernelTestCase
{
    private const NOW = '2026-12-08 12:00:00';

    private EntityManagerInterface $em;
    private MockClock $clock;
    private MenuImportStaleGuard $guard;
    private Restaurant $restaurant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $this->clock = new MockClock(self::NOW);
        $this->guard = new MenuImportStaleGuard($this->em, $this->clock, new NullLogger());
        self::getContainer()->set(MenuImportStaleGuard::class, $this->guard);

        $this->restaurant = new Restaurant();
        $this->restaurant->setName('Stale Import Test');
        $this->restaurant->setSlug('stale-import-test-' . uniqid());
        $this->restaurant->setCurrency('EUR');
        $this->restaurant->setDefaultLanguage('es');
        $this->em->persist($this->restaurant);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    /**
     * @param array<array{0: MenuImportPageStatus, 1: ?string}> $pages status, last write ("-3 minutes"; null: never updated)
     */
    private function batch(MenuImportBatchStatus $status, string $createdAgo, array $pages = []): MenuImportBatch
    {
        $batch = new MenuImportBatch($this->restaurant);
        $batch->setStatus($status);
        $this->em->persist($batch);
        foreach ($pages as $i => [$pageStatus, $updatedAgo]) {
            $page = new MenuImportPage($batch, 'test.jpg', $i, hash('sha256', uniqid('', true)));
            $page->setStatus($pageStatus);
            $this->em->persist($page);
            $batch->addPage($page);
        }
        $this->em->flush();

        $this->setTime($batch, $createdAgo, null);
        foreach ($batch->getPages() as $i => $page) {
            $this->setTime($page, $createdAgo, $pages[$i][1]);
        }

        return $batch;
    }

    private function setTime(object $entity, string $createdAgo, ?string $updatedAgo): void
    {
        $now = new \DateTimeImmutable(self::NOW);
        (new \ReflectionProperty($entity::class, 'createdAt'))->setValue($entity, $now->modify($createdAgo));
        (new \ReflectionProperty($entity::class, 'updatedAt'))->setValue($entity, $updatedAgo === null ? null : $now->modify($updatedAgo));
    }

    public function testLiveImportWithProgressIsLeftAlone(): void
    {
        // Started 40 minutes ago (a big PDF), last page began 3 minutes ago.
        $batch = $this->batch(MenuImportBatchStatus::PROCESSING, '-40 minutes', [
            [MenuImportPageStatus::EXTRACTED, '-20 minutes'],
            [MenuImportPageStatus::ANALYZING, '-3 minutes'],
            [MenuImportPageStatus::PENDING, null],
        ]);

        self::assertTrue($this->guard->hasLiveImport($this->restaurant));
        self::assertTrue($this->changer()->hasImportInProgress($this->restaurant), 'still blocks the language change');
        self::assertFalse($this->guard->failIfStale($batch));
        self::assertSame(MenuImportBatchStatus::PROCESSING, $batch->getStatus());
        self::assertNull($batch->getErrorMessage());
        self::assertSame(
            [MenuImportPageStatus::EXTRACTED, MenuImportPageStatus::ANALYZING, MenuImportPageStatus::PENDING],
            array_map(static fn (MenuImportPage $p) => $p->getStatus(), $batch->getPages()->toArray()),
        );
    }

    public function testDeadImportIsFailedAndUnblocksTheLanguageChange(): void
    {
        $batch = $this->batch(MenuImportBatchStatus::PROCESSING, '-30 minutes', [
            [MenuImportPageStatus::EXTRACTED, '-20 minutes'],
            [MenuImportPageStatus::ANALYZING, '-14 minutes'],
            [MenuImportPageStatus::PENDING, null],
        ]);

        // 14 minutes without progress: still taken as alive.
        self::assertTrue($this->changer()->hasImportInProgress($this->restaurant));
        self::assertSame(MenuImportBatchStatus::PROCESSING, $batch->getStatus());

        $this->clock->modify('+1 minute');
        self::assertFalse($this->changer()->hasImportInProgress($this->restaurant), 'no longer blocks');

        $this->em->clear();
        $batch = $this->em->find(MenuImportBatch::class, $batch->getId());
        self::assertSame(MenuImportBatchStatus::FAILED, $batch->getStatus());
        self::assertSame(MenuImportStaleGuard::STALLED_ERROR, $batch->getErrorMessage());
        self::assertTrue(MenuImportStaleGuard::isStalled($batch));
        $pages = $batch->getPages()->toArray();
        self::assertSame(MenuImportPageStatus::EXTRACTED, $pages[0]->getStatus(), 'a page already read stays read');
        foreach ([$pages[1], $pages[2]] as $page) {
            self::assertSame(MenuImportPageStatus::FAILED, $page->getStatus());
            self::assertTrue($page->isTemporaryFailure(), 'the end screen never blames the photo');
        }
    }

    public function testUploadedImportThatNeverStartedIsFailed(): void
    {
        $batch = $this->batch(MenuImportBatchStatus::UPLOADED, '-15 minutes', [
            [MenuImportPageStatus::PENDING, null],
        ]);

        self::assertFalse($this->guard->hasLiveImport($this->restaurant));
        self::assertSame(MenuImportBatchStatus::FAILED, $batch->getStatus());
        self::assertSame(MenuImportStaleGuard::STALLED_ERROR, $batch->getErrorMessage());
        self::assertSame(MenuImportPageStatus::FAILED, $batch->getPages()->first()->getStatus());
    }

    public function testFinishedImportIsNeverTouched(): void
    {
        $batch = $this->batch(MenuImportBatchStatus::READY_FOR_REVIEW, '-3 days', [
            [MenuImportPageStatus::EXTRACTED, '-3 days'],
        ]);

        self::assertFalse($this->guard->failIfStale($batch));
        self::assertSame(MenuImportBatchStatus::READY_FOR_REVIEW, $batch->getStatus());
        self::assertNull($batch->getErrorMessage());
    }

    public function testLateProcessDoesNotOverwriteTheFailure(): void
    {
        // The background process's own copy: an extracted page, still "processing"...
        $batch = $this->batch(MenuImportBatchStatus::PROCESSING, '-30 minutes', [
            [MenuImportPageStatus::EXTRACTED, '-20 minutes'],
        ]);
        $page = $batch->getPages()->first();
        $page->setDetectedLocale('es');
        $page->setExtractedData(['detected_language' => 'es', 'categories' => [
            ['name' => 'Entrantes', 'products' => [[
                'name' => 'Croquetas', 'name_uncertain' => false, 'description' => null, 'description_uncertain' => false,
                'price' => 9.5, 'price_uncertain' => false, 'supplement_price' => null, 'recommended' => false,
                'ingredients' => [], 'dietary_markers' => [],
            ]]],
        ]]);
        $this->em->flush();
        // ...while another request has meanwhile failed it in the DB.
        $this->em->getConnection()->executeStatement(
            'UPDATE menu_import_batch SET status = ?, error_message = ? WHERE id = ?',
            [MenuImportBatchStatus::FAILED->value, MenuImportStaleGuard::STALLED_ERROR, $batch->getId()],
        );

        $result = self::getContainer()->get(MenuImportAssembler::class)->assemble($batch);

        self::assertSame(0, $result->productsCreated);
        self::assertSame(0, $result->categoriesCreated);
        self::assertSame([], $this->em->getRepository(Product::class)->findBy(['importBatch' => $batch]));
        $this->em->clear();
        $batch = $this->em->find(MenuImportBatch::class, $batch->getId());
        self::assertSame(MenuImportBatchStatus::FAILED, $batch->getStatus());
        self::assertSame(MenuImportStaleGuard::STALLED_ERROR, $batch->getErrorMessage());
    }

    private function changer(): MenuLanguageChanger
    {
        return self::getContainer()->get(MenuLanguageChanger::class);
    }
}
