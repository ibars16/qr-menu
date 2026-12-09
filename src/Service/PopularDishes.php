<?php

namespace App\Service;

use App\Entity\Restaurant;
use App\Repository\ProductViewRepository;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The public menu's "Popular" badge: the top few most-viewed dishes over
 * the last 30 days, but only once each has real traffic behind it — a
 * 2-view badge on a brand-new restaurant would just look fake, so an
 * under-trafficked restaurant simply shows no badges at all.
 *
 * Kept for an hour per restaurant in cache.app instead of counting 30 days
 * of views on every menu visit: a badge an hour behind is fine. Not tied to
 * Restaurant::$menuContentVersion (it follows traffic, not the owner's
 * edits); an id of a dish deleted meanwhile just matches no card.
 */
class PopularDishes
{
    public const LIMIT = 3;
    public const MIN_VIEWS = 10;
    public const TTL_SECONDS = 3600;

    public function __construct(
        private readonly ProductViewRepository $productViewRepository,
        private readonly CacheInterface $cache,
    ) {
    }

    /** @return list<int> product ids, most viewed first */
    public function ids(Restaurant $restaurant): array
    {
        return $this->cache->get(self::cacheKey((int) $restaurant->getId()), function (ItemInterface $item) use ($restaurant): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return array_values(array_map(
                static fn (array $row) => $row['productId'],
                array_filter(
                    $this->productViewRepository->topProductIds($restaurant, new \DateTimeImmutable('-30 days'), self::LIMIT),
                    static fn (array $row) => $row['views'] >= self::MIN_VIEWS
                )
            ));
        });
    }

    public static function cacheKey(int $restaurantId): string
    {
        return 'menu_popular_r' . $restaurantId;
    }
}
