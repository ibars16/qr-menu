<?php

namespace App\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * The pg_trgm GIN indexes behind ingredient autocomplete (migration
 * Version20260712130000 and the global library's twin) can't be declared
 * on an entity: Doctrine has no way to say "USING gin (name
 * gin_trgm_ops)". Without this, the schema Doctrine builds from the
 * mapping lacks them, so doctrine:schema:validate reports the DB out of
 * sync and any generated diff would DROP them.
 *
 * Added here as plain indexes on `name` under their real names: that's
 * all DBAL reads back from PostgreSQL for them, so the comparison matches.
 * The real definition lives only in the migrations — never create these
 * from the mapping (schema:create would make a btree).
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class TrigramIndexSchemaListener
{
    /** table => index name, both on the `name` column. */
    private const INDEXES = [
        'ingredient_translation'        => 'idx_ingredient_translation_name_trgm',
        'global_ingredient_translation' => 'idx_global_ingredient_translation_name_trgm',
    ];

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $schema = $args->getSchema();
        foreach (self::INDEXES as $table => $index) {
            if ($schema->hasTable($table) && !$schema->getTable($table)->hasIndex($index)) {
                $schema->getTable($table)->addIndex(['name'], $index);
            }
        }
    }
}
