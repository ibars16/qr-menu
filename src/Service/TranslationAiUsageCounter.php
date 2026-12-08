<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * The monthly count of the translation AI calls made for each restaurant
 * (translation_ai_usage, see TranslationAiUsage): by app:translations:complete
 * and by the loading screen (MenuController::warmTranslations()), one shared
 * cap of MONTHLY_CALLS. Only answered calls count (TranslationAiCallMeter).
 * Plain SQL, so the command's EntityManager::clear() between pairs never
 * touches it.
 */
final class TranslationAiUsageCounter
{
    /** The cap per restaurant and calendar month, command and loading screen together (--monthly-calls overrides it for a run). */
    public const MONTHLY_CALLS = 1500;

    public function __construct(
        private readonly Connection     $connection,
        private readonly ClockInterface $clock,
    ) {}

    /** "2026-12": the month the calls are counted in. */
    public function currentMonth(): string
    {
        return $this->clock->now()->format('Y-m');
    }

    public function used(int $restaurantId, string $month): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT calls FROM translation_ai_usage WHERE restaurant_id = ? AND month = ?',
            [$restaurantId, $month],
        );
    }

    public function add(int $restaurantId, string $month, int $calls): void
    {
        if ($calls <= 0) {
            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO translation_ai_usage (restaurant_id, month, calls) VALUES (?, ?, ?)
             ON CONFLICT (restaurant_id, month) DO UPDATE SET calls = translation_ai_usage.calls + EXCLUDED.calls',
            [$restaurantId, $month, $calls],
        );
    }
}
