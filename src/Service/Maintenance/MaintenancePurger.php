<?php

namespace App\Service\Maintenance;

use App\Entity\MenuImportBatch;
use App\Enum\MenuImportBatchStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What app:maintenance:purge deletes — the rows and files that only ever
 * grow and that nothing needs past a certain age:
 *
 * - menu imports (menu_import_batch, its pages by ON DELETE CASCADE, and
 *   their photos in uploads/menu-imports/<restaurant>/<batch>) older than
 *   IMPORT_DAYS, finished (completed / failed) or dead (uploaded /
 *   processing that long is a process that died). Never one waiting for
 *   the owner's review (ready_for_review) nor one whose AI photos Carta can
 *   still offer ("Continuar" / "Crear el resto": aiPhotosStatus running,
 *   paused or trial — AiPhotoBatch::noticesFor()). The dishes and
 *   categories it created stay: their import_batch_id goes to NULL. The
 *   daily import cap (MenuImportQuota) only counts today's.
 * - dish views (product_view) and Smart Waiter exchange logs older than
 *   STATS_MONTHS: the owner's stats read the last 30 days.
 * - translation_ai_usage months older than STATS_MONTHS: the cap only
 *   reads the current month.
 * - AI photo drafts (var/ai_photo_drafts) older than DRAFT_DAYS:
 *   DishPhotoStorage deletes a restaurant's old drafts only when that
 *   restaurant makes a new one.
 *
 * Folders in uploads/menu-imports with no import row are only listed,
 * never deleted.
 *
 * Never touched: var/ai_photo_originals ("Volver a la original"), the
 * dishes' photos, restaurants and their AI counters, anything billing.
 *
 * $restaurantIds limits every section to those restaurants (tests); the
 * command passes null: the whole platform.
 */
final class MaintenancePurger
{
    public const IMPORT_DAYS = 30;
    public const STATS_MONTHS = 13;
    public const DRAFT_DAYS = 2;

    private const CHUNK = 5000;

    public function __construct(
        private readonly Connection $connection,
        private readonly ClockInterface $clock,
        #[Autowire('%app.uploads_dir%')] private readonly string $uploadsDir,
        #[Autowire('%app.ai_photo_drafts_dir%')] private readonly string $draftsDir,
    ) {
    }

    /**
     * Counts (and, with $force, deletes) every section.
     *
     * @param int[]|null $restaurantIds
     *
     * @return list<PurgeSection>
     */
    public function run(bool $force, ?array $restaurantIds = null): array
    {
        return [
            $this->imports($force, $restaurantIds),
            $this->orphanImportDirs($restaurantIds),
            $this->table('product_view', 'pv', 'Visitas a platos', $force, $restaurantIds),
            $this->table('smart_waiter_exchange_log', 'sw', 'Registros del camarero', $force, $restaurantIds),
            $this->translationUsage($force, $restaurantIds),
            $this->drafts($force, $restaurantIds),
        ];
    }

    /** @param int[]|null $restaurantIds */
    private function imports(bool $force, ?array $restaurantIds): PurgeSection
    {
        [$where, $params, $types] = $this->importWhere($restaurantIds);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT b.id, b.restaurant_id,
                    (SELECT COUNT(*) FROM menu_import_page p WHERE p.batch_id = b.id) AS pages,
                    pg_column_size(b.*) + COALESCE((SELECT SUM(pg_column_size(p.*)) FROM menu_import_page p WHERE p.batch_id = b.id), 0) AS row_bytes
               FROM menu_import_batch b
              WHERE ' . $where . '
              ORDER BY b.id',
            $params,
            $types,
        );

        $pages = 0;
        $dbBytes = 0;
        $fileBytes = 0;
        foreach ($rows as $row) {
            $pages += (int) $row['pages'];
            $dbBytes += (int) $row['row_bytes'];
            $fileBytes += $this->dirBytes($this->importDir((int) $row['restaurant_id'], (int) $row['id']));
        }

        $section = new PurgeSection(
            'Importaciones de carta',
            sprintf('terminadas o muertas, > %d días, sin revisión ni fotos IA pendientes', self::IMPORT_DAYS),
            count($rows),
            sprintf('%d importaciones (%d páginas)', count($rows), $pages),
            $fileBytes,
            $dbBytes,
        );
        if (!$force || $rows === []) {
            return $section;
        }

        // The same conditions again: an import that changed since the
        // SELECT (the owner resumed its AI photos) is left alone, and so
        // are its photos.
        $deleted = [];
        foreach (array_chunk(array_map(fn (array $r) => (int) $r['id'], $rows), 500) as $ids) {
            $deleted = array_merge($deleted, $this->connection->fetchFirstColumn(
                'DELETE FROM menu_import_batch b WHERE ' . $where . ' AND b.id IN (:ids) RETURNING b.id',
                $params + ['ids' => $ids],
                $types + ['ids' => ArrayParameterType::INTEGER],
            ));
        }
        $deleted = array_flip(array_map('intval', $deleted));
        $section->deleted = count($deleted);

        foreach ($rows as $row) {
            if (!isset($deleted[(int) $row['id']])) {
                continue;
            }
            $dir = $this->importDir((int) $row['restaurant_id'], (int) $row['id']);
            try {
                $this->removeDir($dir);
                @rmdir(dirname($dir)); // the restaurant's folder, only if now empty
            } catch (\Throwable $e) {
                $section->errors[] = $dir . ': ' . $e->getMessage();
            }
        }

        return $section;
    }

    /** @param int[]|null $restaurantIds @return array{0: string, 1: array, 2: array} */
    private function importWhere(?array $restaurantIds): array
    {
        $where = 'b.created_at < :cutoff AND COALESCE(b.updated_at, b.created_at) < :cutoff
                  AND b.status IN (:statuses)
                  AND (b.ai_photos_status IS NULL OR b.ai_photos_status NOT IN (:openAiPhotos))';
        $params = [
            'cutoff' => $this->clock->now()->modify('-' . self::IMPORT_DAYS . ' days')->format('Y-m-d H:i:s'),
            'statuses' => [
                MenuImportBatchStatus::COMPLETED->value,
                MenuImportBatchStatus::FAILED->value,
                MenuImportBatchStatus::UPLOADED->value,
                MenuImportBatchStatus::PROCESSING->value,
            ],
            'openAiPhotos' => [MenuImportBatch::AI_PHOTOS_RUNNING, MenuImportBatch::AI_PHOTOS_PAUSED, MenuImportBatch::AI_PHOTOS_TRIAL],
        ];
        $types = ['statuses' => ArrayParameterType::STRING, 'openAiPhotos' => ArrayParameterType::STRING];
        if ($restaurantIds !== null) {
            $where .= ' AND b.restaurant_id IN (:restaurantIds)';
            $params['restaurantIds'] = $restaurantIds;
            $types['restaurantIds'] = ArrayParameterType::INTEGER;
        }

        return [$where, $params, $types];
    }

    /** @param int[]|null $restaurantIds */
    private function orphanImportDirs(?array $restaurantIds): PurgeSection
    {
        $root = $this->uploadsDir . '/menu-imports';
        $known = array_flip(array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM menu_import_batch')));

        $count = 0;
        $bytes = 0;
        foreach ($this->numericSubdirs($root) as $restaurantId) {
            if ($restaurantIds !== null && !in_array($restaurantId, $restaurantIds, true)) {
                continue;
            }
            foreach ($this->numericSubdirs($root . '/' . $restaurantId) as $batchId) {
                if (!isset($known[$batchId])) {
                    ++$count;
                    $bytes += $this->dirBytes($this->importDir($restaurantId, $batchId));
                }
            }
        }

        return new PurgeSection('Carpetas de importación sin fila', 'solo se listan, nunca se borran', $count, sprintf('%d carpetas', $count), $bytes, 0, listOnly: true);
    }

    /** @param int[]|null $restaurantIds */
    private function table(string $table, string $alias, string $label, bool $force, ?array $restaurantIds): PurgeSection
    {
        $where = $alias . '.created_at < :cutoff';
        $params = ['cutoff' => $this->clock->now()->modify('-' . self::STATS_MONTHS . ' months')->format('Y-m-d H:i:s')];
        $types = [];
        if ($restaurantIds !== null) {
            $where .= ' AND ' . $alias . '.restaurant_id IN (:restaurantIds)';
            $params['restaurantIds'] = $restaurantIds;
            $types['restaurantIds'] = ArrayParameterType::INTEGER;
        }

        $row = $this->connection->fetchAssociative(
            "SELECT COUNT(*) AS n, COALESCE(SUM(pg_column_size($alias.*)), 0) AS bytes FROM $table $alias WHERE $where",
            $params,
            $types,
        );
        $section = new PurgeSection($label, sprintf('> %d meses', self::STATS_MONTHS), (int) $row['n'], sprintf('%d filas', (int) $row['n']), 0, (int) $row['bytes']);
        if (!$force || $section->count === 0) {
            return $section;
        }

        // In chunks, so a big first run never holds one long lock.
        do {
            $n = $this->connection->executeStatement(
                "DELETE FROM $table WHERE id IN (SELECT $alias.id FROM $table $alias WHERE $where LIMIT " . self::CHUNK . ')',
                $params,
                $types,
            );
            $section->deleted += $n;
        } while ($n > 0);

        return $section;
    }

    /** @param int[]|null $restaurantIds */
    private function translationUsage(bool $force, ?array $restaurantIds): PurgeSection
    {
        $where = 't.month < :month';
        $params = ['month' => $this->clock->now()->modify('first day of this month')->modify('-' . self::STATS_MONTHS . ' months')->format('Y-m')];
        $types = [];
        if ($restaurantIds !== null) {
            $where .= ' AND t.restaurant_id IN (:restaurantIds)';
            $params['restaurantIds'] = $restaurantIds;
            $types['restaurantIds'] = ArrayParameterType::INTEGER;
        }

        $row = $this->connection->fetchAssociative(
            "SELECT COUNT(*) AS n, COALESCE(SUM(pg_column_size(t.*)), 0) AS bytes FROM translation_ai_usage t WHERE $where",
            $params,
            $types,
        );
        $section = new PurgeSection('Uso de IA de traducción', sprintf('meses de hace > %d meses', self::STATS_MONTHS), (int) $row['n'], sprintf('%d filas', (int) $row['n']), 0, (int) $row['bytes']);
        if ($force && $section->count > 0) {
            $section->deleted = $this->connection->executeStatement("DELETE FROM translation_ai_usage t WHERE $where", $params, $types);
        }

        return $section;
    }

    /** @param int[]|null $restaurantIds */
    private function drafts(bool $force, ?array $restaurantIds): PurgeSection
    {
        $limit = $this->clock->now()->getTimestamp() - self::DRAFT_DAYS * 86400;
        $files = [];
        $bytes = 0;
        foreach ($this->numericSubdirs($this->draftsDir) as $restaurantId) {
            if ($restaurantIds !== null && !in_array($restaurantId, $restaurantIds, true)) {
                continue;
            }
            foreach (new \FilesystemIterator($this->draftsDir . '/' . $restaurantId) as $file) {
                if ($file->isFile() && !$file->isLink() && $file->getMTime() < $limit) {
                    $files[] = $file->getPathname();
                    $bytes += $file->getSize();
                }
            }
        }

        $section = new PurgeSection('Borradores de fotos IA', sprintf('> %d días', self::DRAFT_DAYS), count($files), sprintf('%d ficheros', count($files)), $bytes, 0);
        if ($force) {
            foreach ($files as $path) {
                if (@unlink($path)) {
                    ++$section->deleted;
                } elseif (is_file($path)) {
                    $section->errors[] = $path;
                }
            }
        }

        return $section;
    }

    private function importDir(int $restaurantId, int $batchId): string
    {
        return $this->uploadsDir . '/menu-imports/' . $restaurantId . '/' . $batchId;
    }

    /** @return list<int> the all-digit names of the folders directly inside $dir */
    private function numericSubdirs(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $ids = [];
        foreach (new \FilesystemIterator($dir) as $entry) {
            if ($entry->isDir() && !$entry->isLink() && ctype_digit($entry->getFilename())) {
                $ids[] = (int) $entry->getFilename();
            }
        }
        sort($ids);

        return $ids;
    }

    private function dirBytes(string $dir): int
    {
        if (!is_dir($dir) || is_link($dir)) {
            return 0;
        }
        $bytes = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && !$file->isLink()) {
                $bytes += $file->getSize();
            }
        }

        return $bytes;
    }

    /** Deletes $dir and what's in it; links are removed, never followed. */
    private function removeDir(string $dir): void
    {
        if (is_link($dir)) {
            unlink($dir);

            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($dir);
    }
}
