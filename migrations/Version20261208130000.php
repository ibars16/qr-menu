<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * restaurant.theme had a stale DEFAULT 'classic' in some databases (dev)
 * and none in others (test): 'classic' is a theme removed in
 * Version20260902214153, and Doctrine always inserts the entity's own
 * value ('classic-dark'), so the default was never used. The mapping
 * declares none: dropped here so every database matches it.
 * DROP DEFAULT on a column without one is a no-op in PostgreSQL.
 */
final class Version20261208130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Drop the stale DEFAULT 'classic' of restaurant.theme";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE restaurant ALTER theme DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        // Nothing to put back: the old default named a theme that no longer
        // exists, and not every database had it.
    }
}
