<?php

namespace App\Service;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * The monthly count of the AI calls app:translations:complete made for each
 * restaurant (translation_ai_usage, see TranslationAiUsage). Plain SQL, so
 * the command's EntityManager::clear() between pairs never touches it.
 */
final class TranslationAiUsageCounter
{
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
