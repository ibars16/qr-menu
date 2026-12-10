<?php

namespace App\Tests\Service\Maintenance;

use App\Entity\Category;
use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Enum\MenuImportBatchStatus;
use App\Service\Maintenance\MaintenancePurger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * MaintenancePurger limited to this test's restaurants (never the rest of
 * the test DB): what goes, what stays, and that a simulation deletes nothing.
 */
final class MaintenancePurgerTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $conn;
    private MaintenancePurger $purger;
    private string $uploadsDir;
    private string $draftsDir;
    /** @var int[] */
    private array $restaurantIds = [];
    /** @var array<string, int> */
    private array $batch = [];
    private int $productId;

    protected function setUp(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->conn = $c->get(Connection::class);
        $this->purger = $c->get(MaintenancePurger::class);
        $this->uploadsDir = $c->getParameter('app.uploads_dir');
        $this->draftsDir = $c->getParameter('app.ai_photo_drafts_dir');

        $a = $this->restaurant();
        $b = $this->restaurant();
        $category = new Category();
        $category->setRestaurant($a);
        $this->em->persist($category);
        $product = new Product();
        $product->setCategory($category);
        $product->setBasePrice(1000);
        $this->em->persist($product);

        $make = function (string $key, Restaurant $r, MenuImportBatchStatus $status, ?string $ai, string $age) {
            $batch = new MenuImportBatch($r);
            $batch->setStatus($status);
            $batch->setAiPhotosStatus($ai);
            $this->em->persist($batch);
            $this->em->persist(new MenuImportPage($batch, 'uploads/menu-imports/x.jpg', 0, str_repeat('a', 64)));
            $this->em->flush();
            $this->conn->executeStatement('UPDATE menu_import_batch SET created_at = ?, updated_at = ? WHERE id = ?', [$age, $age, $batch->getId()]);
            $dir = $this->uploadsDir . '/menu-imports/' . $r->getId() . '/' . $batch->getId();
            mkdir($dir, 0775, true);
            file_put_contents($dir . '/0.jpg', str_repeat('x', 1000));
            $this->batch[$key] = $batch->getId();
        };
        $old = (new \DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s');
        $recent = (new \DateTimeImmutable('-5 days'))->format('Y-m-d H:i:s');
        $make('completed', $a, MenuImportBatchStatus::COMPLETED, MenuImportBatch::AI_PHOTOS_DONE, $old);
        $make('processing', $a, MenuImportBatchStatus::PROCESSING, null, $old);
        $make('review', $a, MenuImportBatchStatus::READY_FOR_REVIEW, null, $old);
        $make('trial', $a, MenuImportBatchStatus::COMPLETED, MenuImportBatch::AI_PHOTOS_TRIAL, $old);
        $make('paused', $a, MenuImportBatchStatus::COMPLETED, MenuImportBatch::AI_PHOTOS_PAUSED, $old);
        $make('recent', $a, MenuImportBatchStatus::COMPLETED, null, $recent);
        $make('otherRestaurant', $b, MenuImportBatchStatus::COMPLETED, null, $old);
        $this->productId = $product->getId();
        $this->conn->executeStatement('UPDATE product SET import_batch_id = ? WHERE id = ?', [$this->batch['completed'], $this->productId]);

        // A folder with no import row: listed, never deleted.
        mkdir($this->uploadsDir . '/menu-imports/' . $a->getId() . '/999999999', 0775, true);
        file_put_contents($this->uploadsDir . '/menu-imports/' . $a->getId() . '/999999999/0.jpg', 'x');

        $months14 = (new \DateTimeImmutable('-14 months'))->format('Y-m-d H:i:s');
        $months12 = (new \DateTimeImmutable('-12 months'))->format('Y-m-d H:i:s');
        foreach ([$months14, $months12] as $at) {
            $this->conn->executeStatement('INSERT INTO product_view (restaurant_id, product_id, created_at) VALUES (?, ?, ?)', [$a->getId(), $this->productId, $at]);
            $this->conn->executeStatement("INSERT INTO smart_waiter_exchange_log (restaurant_id, conversation_id, locale, complexity, success, attempts_count, created_at) VALUES (?, 'c', 'es', 'simple', true, 1, ?)", [$a->getId(), $at]);
        }
        $this->conn->executeStatement('INSERT INTO translation_ai_usage (restaurant_id, month, calls) VALUES (?, ?, 1), (?, ?, 1)', [
            $a->getId(), (new \DateTimeImmutable('first day of this month'))->modify('-15 months')->format('Y-m'),
            $a->getId(), (new \DateTimeImmutable())->format('Y-m'),
        ]);

        $drafts = $this->draftsDir . '/' . $a->getId();
        mkdir($drafts, 0775, true);
        file_put_contents($drafts . '/old.jpg', 'x');
        touch($drafts . '/old.jpg', time() - 3 * 86400);
        file_put_contents($drafts . '/new.jpg', 'x');
    }

    protected function tearDown(): void
    {
        foreach ($this->restaurantIds as $id) {
            $this->conn->executeStatement('DELETE FROM product_view WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM smart_waiter_exchange_log WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM translation_ai_usage WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM product WHERE category_id IN (SELECT id FROM category WHERE restaurant_id = ?)', [$id]);
            $this->conn->executeStatement('DELETE FROM category WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM menu_import_batch WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM restaurant WHERE id = ?', [$id]);
            $this->removeDir($this->uploadsDir . '/menu-imports/' . $id);
            $this->removeDir($this->draftsDir . '/' . $id);
        }
        parent::tearDown();
    }

    public function testSimulationCountsAndDeletesNothing(): void
    {
        $sections = $this->sections(false);

        self::assertSame(2, $sections['Importaciones de carta']->count);
        self::assertSame(2000, $sections['Importaciones de carta']->diskBytes);
        self::assertSame(1, $sections['Carpetas de importación sin fila']->count);
        self::assertSame(1, $sections['Visitas a platos']->count);
        self::assertSame(1, $sections['Registros del camarero']->count);
        self::assertSame(1, $sections['Uso de IA de traducción']->count);
        self::assertSame(1, $sections['Borradores de fotos IA']->count);
        foreach ($sections as $section) {
            self::assertSame(0, $section->deleted);
        }
        self::assertSame(7, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM menu_import_batch WHERE restaurant_id IN (?, ?)', $this->restaurantIds));
        self::assertDirectoryExists($this->importDir('completed'));
        self::assertFileExists($this->draftsDir . '/' . $this->restaurantIds[0] . '/old.jpg');
    }

    public function testForceDeletesOnlyWhatIsOldAndClosed(): void
    {
        $sections = $this->sections(true);

        self::assertSame(2, $sections['Importaciones de carta']->deleted);
        $left = $this->conn->fetchFirstColumn('SELECT id FROM menu_import_batch WHERE restaurant_id IN (?, ?) ORDER BY id', $this->restaurantIds);
        $expected = [$this->batch['review'], $this->batch['trial'], $this->batch['paused'], $this->batch['recent'], $this->batch['otherRestaurant']];
        sort($expected);
        self::assertSame($expected, array_map('intval', $left));
        self::assertDirectoryDoesNotExist($this->importDir('completed'));
        self::assertDirectoryDoesNotExist($this->importDir('processing'));
        self::assertDirectoryExists($this->importDir('review'));
        self::assertDirectoryExists($this->importDir('otherRestaurant'));
        self::assertDirectoryExists($this->uploadsDir . '/menu-imports/' . $this->restaurantIds[0] . '/999999999');
        self::assertSame(0, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM menu_import_page WHERE batch_id = ?', [$this->batch['completed']]));
        // The dish the import created stays, unlinked.
        self::assertNull($this->conn->fetchOne('SELECT import_batch_id FROM product WHERE id = ?', [$this->productId]));

        $a = $this->restaurantIds[0];
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM product_view WHERE restaurant_id = ?', [$a]));
        self::assertSame(1, (int) $this->conn->fetchOne('SELECT COUNT(*) FROM smart_waiter_exchange_log WHERE restaurant_id = ?', [$a]));
        self::assertSame([(new \DateTimeImmutable())->format('Y-m')], $this->conn->fetchFirstColumn('SELECT month FROM translation_ai_usage WHERE restaurant_id = ?', [$a]));
        self::assertFileDoesNotExist($this->draftsDir . '/' . $a . '/old.jpg');
        self::assertFileExists($this->draftsDir . '/' . $a . '/new.jpg');
    }

    /** @return array<string, \App\Service\Maintenance\PurgeSection> */
    private function sections(bool $force): array
    {
        $byLabel = [];
        foreach ($this->purger->run($force, [$this->restaurantIds[0]]) as $section) {
            $byLabel[$section->label] = $section;
        }

        return $byLabel;
    }

    private function importDir(string $key): string
    {
        $rid = $key === 'otherRestaurant' ? $this->restaurantIds[1] : $this->restaurantIds[0];

        return $this->uploadsDir . '/menu-imports/' . $rid . '/' . $this->batch[$key];
    }

    private function restaurant(): Restaurant
    {
        $r = new Restaurant();
        $r->setName('Purge test');
        $r->setSlug('purge-test-' . uniqid());
        $r->setPrimaryColor('#000000');
        $r->setCurrency('EUR');
        $r->setDefaultLanguage('es');
        $this->em->persist($r);
        $this->em->flush();
        $this->restaurantIds[] = $r->getId();

        return $r;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
