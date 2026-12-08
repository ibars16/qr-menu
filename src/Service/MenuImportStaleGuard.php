<?php

namespace App\Service;

use App\Entity\MenuImportBatch;
use App\Entity\Restaurant;
use App\Enum\MenuImportBatchStatus;
use App\Enum\MenuImportPageStatus;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * An import whose background process died (killed, out of memory, container
 * restarted) or never started stays "uploaded"/"processing" for ever: nothing
 * else ever moves it on. Without progress for STALE_AFTER_MINUTES it is
 * taken as dead and marked failed, so it stops blocking the main-language
 * change (MenuLanguageChanger) and the status screen ends on the usual
 * "try again" screen. Checked when looked at — no cron.
 *
 * Progress = the batch's or any of its pages' last write: every page is
 * flushed as it starts ("analyzing") and as it ends, and one page takes a
 * few minutes at worst (3 attempts, MenuImportExtractionService), so a
 * large import that is still alive is never touched.
 *
 * If the process was only slow and comes back later, MenuImportAssembler
 * sees the batch failed and leaves it alone.
 */
final class MenuImportStaleGuard
{
    public const STALE_AFTER_MINUTES = 15;

    /** errorMessage of a batch failed here: log/DB only — the owner sees the usual "try again" text. */
    public const STALLED_ERROR = 'Stalled: no progress in 15 min';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $menuImportLogger,
    ) {}

    /** Has the restaurant an import still really being read? Fails the dead ones on the way. */
    public function hasLiveImport(Restaurant $restaurant): bool
    {
        /** @var MenuImportBatch[] $batches */
        $batches = $this->em->createQueryBuilder()
            ->select('b')
            ->from(MenuImportBatch::class, 'b')
            ->where('b.restaurant = :restaurant')
            ->andWhere('b.status IN (:statuses)')
            ->setParameter('restaurant', $restaurant)
            ->setParameter('statuses', [MenuImportBatchStatus::UPLOADED, MenuImportBatchStatus::PROCESSING])
            ->getQuery()
            ->getResult();

        $live = false;
        foreach ($batches as $batch) {
            if (!$this->failIfStale($batch)) {
                $live = true;
            }
        }

        return $live;
    }

    public function isStale(MenuImportBatch $batch): bool
    {
        if (!in_array($batch->getStatus(), [MenuImportBatchStatus::UPLOADED, MenuImportBatchStatus::PROCESSING], true)) {
            return false;
        }

        return $this->lastActivity($batch) <= $this->clock->now()->modify(sprintf('-%d minutes', self::STALE_AFTER_MINUTES));
    }

    /** Marks a dead import failed (flushes). True if it did. */
    public function failIfStale(MenuImportBatch $batch): bool
    {
        if (!$this->isStale($batch)) {
            return false;
        }

        $lastActivity = $this->lastActivity($batch);
        $previousStatus = $batch->getStatus()->value;
        foreach ($batch->getPages() as $page) {
            if (in_array($page->getStatus(), [MenuImportPageStatus::PENDING, MenuImportPageStatus::ANALYZING], true)) {
                $page->setStatus(MenuImportPageStatus::FAILED);
                // Temporary: the end screen says "try again in a few minutes", never blames the photo.
                $page->setErrorMessage(MenuImportExtractionService::TEMPORARY_FAILURE_PREFIX . self::STALLED_ERROR);
            }
        }
        $batch->setStatus(MenuImportBatchStatus::FAILED);
        $batch->setErrorMessage(self::STALLED_ERROR);
        $this->em->flush();

        $this->menuImportLogger->warning('Menu import batch stalled: marked failed', [
            'batchId' => $batch->getId(),
            'previousStatus' => $previousStatus,
            'lastActivity' => $lastActivity->format(\DATE_ATOM),
        ]);

        return true;
    }

    public static function isStalled(MenuImportBatch $batch): bool
    {
        return $batch->getStatus() === MenuImportBatchStatus::FAILED && $batch->getErrorMessage() === self::STALLED_ERROR;
    }

    private function lastActivity(MenuImportBatch $batch): \DateTimeImmutable
    {
        $last = $batch->getUpdatedAt() ?? $batch->getCreatedAt();
        foreach ($batch->getPages() as $page) {
            $at = $page->getUpdatedAt() ?? $page->getCreatedAt();
            if ($at > $last) {
                $last = $at;
            }
        }

        return $last;
    }
}
