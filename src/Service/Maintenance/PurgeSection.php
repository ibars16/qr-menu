<?php

namespace App\Service\Maintenance;

/** One line of app:maintenance:purge's report (MaintenancePurger::run()). */
final class PurgeSection
{
    public int $deleted = 0;
    /** @var list<string> */
    public array $errors = [];

    public function __construct(
        public readonly string $label,
        public readonly string $criterion,
        /** What would go (or went, before deleting): import batches, rows, files. */
        public readonly int $count,
        public readonly string $summary,
        public readonly int $diskBytes,
        /** Approximate: the rows' own size (pg_column_size), indexes not counted. */
        public readonly int $dbBytes,
        /** Reported only, never deleted. */
        public readonly bool $listOnly = false,
    ) {
    }
}
