<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * app:translations:complete: monthly count of the AI calls it made per
 * restaurant, for its cap (--monthly-calls). One row per restaurant and
 * month ("2026-12"); a new month starts from 0. Goes with the restaurant.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create translation_ai_usage (monthly AI-call count of the background translation, per restaurant)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE translation_ai_usage (restaurant_id INT NOT NULL, month VARCHAR(7) NOT NULL, calls INT NOT NULL, PRIMARY KEY (restaurant_id, month))');
        $this->addSql('ALTER TABLE translation_ai_usage ADD CONSTRAINT FK_DF4EFAFCB1E7706E FOREIGN KEY (restaurant_id) REFERENCES restaurant (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE translation_ai_usage');
    }
}
