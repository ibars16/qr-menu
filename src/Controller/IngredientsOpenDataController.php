<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The global ingredient library as an open CSV, under the Open Database
 * License: it derives from the Open Food Facts ingredients taxonomy (ODbL,
 * config/global_ingredients.NOTICE.md), so our version — names, their
 * translations and the allergens — is offered under the same licence.
 * Linked from the legal notice (/aviso-legal, section 4).
 *
 * Only the global library (global_ingredient, its translations and its
 * allergens): never a restaurant's own ingredients nor anything else of a
 * restaurant. One row per ingredient and language; the licence and the
 * source in the "#" lines on top. Built at most once a day (CACHE_KEY) and
 * cacheable by browsers and proxies for a day.
 */
final class IngredientsOpenDataController extends AbstractController
{
    public const CACHE_KEY = 'open_data_ingredients_odbl_csv';
    public const LICENSE_URL = 'https://opendatacommons.org/licenses/odbl/1-0/';
    private const TTL_SECONDS = 86400;

    #[Route('/datos/ingredientes-odbl.csv', name: 'app_ingredients_odbl', methods: ['GET'])]
    public function download(
        Connection $connection,
        CacheInterface $cache,
        #[Autowire('%app.brand_name%')] string $brandName,
    ): Response {
        $csv = $cache->get(self::CACHE_KEY, function (ItemInterface $item) use ($connection, $brandName): string {
            $item->expiresAfter(self::TTL_SECONDS);

            return $this->build($connection, $brandName);
        });

        $response = new Response($csv);
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="ingredientes-odbl.csv"');
        $response->headers->set('Link', '<' . self::LICENSE_URL . '>; rel="license"');
        $response->setPublic();
        $response->setMaxAge(self::TTL_SECONDS);

        return $response;
    }

    private function build(Connection $connection, string $brandName): string
    {
        $allergens = [];
        foreach ($connection->iterateAssociative(
            'SELECT gia.global_ingredient_id AS id, a.code, gia.presence
               FROM global_ingredient_allergen gia
               JOIN allergen a ON a.id = gia.allergen_id
              ORDER BY a.code',
        ) as $row) {
            $allergens[(int) $row['id']][] = $row['code'] . ':' . $row['presence'];
        }

        $out = fopen('php://temp', 'r+');
        fwrite($out, sprintf("# %s ingredient library. Open Database License (ODbL) 1.0: %s\n", $brandName, self::LICENSE_URL));
        fwrite($out, "# Derived from the Open Food Facts ingredients taxonomy, (c) Open Food Facts contributors: https://world.openfoodfacts.org\n");
        fwrite($out, "# allergens: code:presence (contains, may_contain, free_from), separated by |. name_source: dataset, ai or human.\n");
        fputcsv($out, ['code', 'locale', 'name', 'name_source', 'allergens'], escape: '');

        foreach ($connection->iterateAssociative(
            'SELECT gi.id, gi.code, t.locale, t.name, t.source
               FROM global_ingredient gi
               LEFT JOIN global_ingredient_translation t ON t.global_ingredient_id = gi.id
              ORDER BY gi.code, t.locale',
        ) as $row) {
            fputcsv($out, [
                $row['code'],
                $row['locale'] ?? '',
                $row['name'] ?? '',
                $row['source'] ?? '',
                implode('|', $allergens[(int) $row['id']] ?? []),
            ], escape: '');
        }

        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
