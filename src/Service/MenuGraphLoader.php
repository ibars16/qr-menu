<?php

namespace App\Service;

use App\Entity\Category;
use App\Entity\GlobalIngredient;
use App\Entity\Ingredient;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Loads a whole menu in a fixed number of queries, before anything walks
 * it — the one place that does it for the public menu
 * (MenuController::renderMenu()), the Smart Waiter's menu context
 * (MenuContextBuilder::build(), every chat message) and the owner's Carta
 * (/admin/menu). Without it, Doctrine lazy-loads every collection the
 * first time it's touched: per category (its dishes, its names), per dish
 * (names, tags, price variants, ingredient links) and per ingredient (the
 * ingredient itself and its names) — hundreds of queries for an ordinary
 * menu. Pinned by MenuQueryCountTest: the same menu with 5 and with 25
 * dishes must run the same number of queries.
 *
 * Each collection comes in its own fetch-join query (never two to-many
 * joins in one, which would multiply the rows) and lands, through the
 * identity map, on the very objects the caller already holds — a
 * collection already loaded is left as it is.
 *
 * Translation collections are always loaded COMPLETE, never filtered by
 * locale: Doctrine marks a fetch-joined collection as fully loaded, so a
 * filtered one would silently lose the default-language / English / "any
 * name" fallbacks (Product::ingredientDisplayTranslation(), getTranslation()
 * ?? …).
 *
 * $cacheKeyPrefix: same opt-in result cache as
 * ProductRepository::findActiveForRestaurant() — only the public menu
 * passes one (MenuController::menuCacheKeyPrefix()).
 *
 * Not final: unit tests that build menus in memory (never persisted) stub it.
 */
class MenuGraphLoader
{
    private const CACHE_TTL = 21600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductRepository $productRepository,
    ) {
    }

    /**
     * Public menu and Smart Waiter: every category with its dishes and
     * names, the tags with their names, and for the active dishes
     * (returned, same as findActiveForRestaurant()) their names, tags,
     * price variants and ingredients with the ingredients' names — the
     * ingredients of the hidden dishes of active categories too.
     *
     * @return Product[]
     */
    public function loadMenu(Restaurant $restaurant, ?string $cacheKeyPrefix = null): array
    {
        $this->loadCategories($restaurant, $cacheKeyPrefix);
        $this->loadTags($restaurant, $cacheKeyPrefix);

        $products = $this->productRepository->findActiveForRestaurant($restaurant, $cacheKeyPrefix);
        $this->productRepository->warmMenuCollections($products, $cacheKeyPrefix);

        // The hidden dishes of the active categories too, their ingredient
        // links only: the Smart Waiter reads every dish's ingredient names
        // there (OwnerTextTranslationService::ingredientDictionary()).
        $active = [];
        foreach ($products as $product) {
            $active[spl_object_id($product)] = true;
        }
        $hidden = [];
        foreach ($restaurant->getCategories() as $category) {
            if (!$category->isActive()) {
                continue;
            }
            foreach ($category->getProducts() as $product) {
                if (!isset($active[spl_object_id($product)])) {
                    $hidden[] = $product;
                }
            }
        }
        $this->productRepository->warmMenuCollections(
            $hidden,
            $cacheKeyPrefix === null ? null : $cacheKeyPrefix . '_hidden',
            ['ingredientLinks', 'globalIngredientLinks'],
        );

        $this->loadIngredients([...$products, ...$hidden], $cacheKeyPrefix);

        return $products;
    }

    /**
     * The owner's Carta: every category (hidden ones too) with every dish
     * and both their names — what the list renders per row. Tags and
     * ingredients are only read by the dish editor, one dish at a time.
     */
    public function loadCarta(Restaurant $restaurant): void
    {
        $categories = $this->loadCategories($restaurant, null);

        $products = [];
        foreach ($categories as $category) {
            array_push($products, ...$category->getProducts()->toArray());
        }
        $this->productRepository->warmMenuCollections($products, null, ['translations']);
    }

    /**
     * Restaurant::$categories, each Category::$products (same order as its
     * mapping's OrderBy) and each Category::$translations.
     *
     * @return Category[]
     */
    private function loadCategories(Restaurant $restaurant, ?string $cacheKeyPrefix): array
    {
        $query = $this->em->createQueryBuilder()
            ->select('r', 'c', 'p')
            ->from(Restaurant::class, 'r')
            ->leftJoin('r.categories', 'c')
            ->leftJoin('c.products', 'p')
            ->where('r = :restaurant')
            ->setParameter('restaurant', $restaurant)
            ->orderBy('c.id', 'ASC')
            ->addOrderBy('p.position', 'ASC')
            ->addOrderBy('p.id', 'ASC')
            ->getQuery();
        $this->cache($query, $cacheKeyPrefix, '_categories');
        $query->getResult();

        $categories = $restaurant->getCategories()->toArray();
        if ($categories === []) {
            return [];
        }

        $query = $this->em->createQueryBuilder()
            ->select('c', 't')
            ->from(Category::class, 'c')
            ->leftJoin('c.translations', 't')
            ->where('c IN (:categories)')
            ->setParameter('categories', $categories)
            ->getQuery();
        $this->cache($query, $cacheKeyPrefix, '_category_translations');
        $query->getResult();

        return $categories;
    }

    /** Restaurant::$productTags and each tag's names. */
    private function loadTags(Restaurant $restaurant, ?string $cacheKeyPrefix): void
    {
        $query = $this->em->createQueryBuilder()
            ->select('r', 'tag', 't')
            ->from(Restaurant::class, 'r')
            ->leftJoin('r.productTags', 'tag')
            ->leftJoin('tag.translations', 't')
            ->where('r = :restaurant')
            ->setParameter('restaurant', $restaurant)
            ->orderBy('tag.position', 'ASC')
            ->addOrderBy('tag.id', 'ASC')
            ->getQuery();
        $this->cache($query, $cacheKeyPrefix, '_tags');
        $query->getResult();
    }

    /**
     * The ingredients behind the dishes' (already loaded) ingredient links,
     * private and global, each with all its names — one query per kind,
     * which also initializes the links' still-unloaded ingredient proxies.
     *
     * @param Product[] $products
     */
    private function loadIngredients(array $products, ?string $cacheKeyPrefix): void
    {
        $ingredientIds = $globalIds = [];
        foreach ($products as $product) {
            foreach ($product->getIngredientLinks() as $link) {
                $ingredientIds[$link->getIngredient()->getId()] = true;
            }
            foreach ($product->getGlobalIngredientLinks() as $link) {
                $globalIds[$link->getGlobalIngredient()->getId()] = true;
            }
        }

        foreach ([[Ingredient::class, $ingredientIds, '_ingredients'], [GlobalIngredient::class, $globalIds, '_global_ingredients']] as [$class, $ids, $suffix]) {
            if ($ids === []) {
                continue;
            }
            $query = $this->em->createQueryBuilder()
                ->select('i', 't')
                ->from($class, 'i')
                ->leftJoin('i.translations', 't')
                ->where('i.id IN (:ids)')
                ->setParameter('ids', array_keys($ids))
                ->getQuery();
            $this->cache($query, $cacheKeyPrefix, $suffix);
            $query->getResult();
        }
    }

    private function cache(\Doctrine\ORM\Query $query, ?string $cacheKeyPrefix, string $suffix): void
    {
        if ($cacheKeyPrefix !== null) {
            $query->enableResultCache(self::CACHE_TTL, $cacheKeyPrefix . $suffix);
        }
    }
}
