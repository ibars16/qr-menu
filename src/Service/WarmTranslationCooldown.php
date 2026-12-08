<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * After the loading screen's translation of a restaurant + language failed
 * (an error, or the AI failing or rate limited: MenuController::
 * warmTranslations()), the loading screen doesn't ask the AI for that pair
 * again for SECONDS — each visit meanwhile just shows the menu as it is.
 * app:translations:complete ignores it and goes on as usual.
 *
 * Kept in a cache pool (no table, no migration). The time it started is
 * stored and compared with the clock, so a test moves on with a MockClock;
 * the cache's own expiry only cleans up.
 */
final class WarmTranslationCooldown
{
    public const SECONDS = 600;

    public function __construct(
        #[Autowire(service: 'cache.warm_translation_cooldown')]
        private readonly CacheItemPoolInterface $pool,
        private readonly ClockInterface $clock,
    ) {}

    public function start(int $restaurantId, string $locale): void
    {
        $item = $this->pool->getItem(self::key($restaurantId, $locale));
        $item->set($this->clock->now()->getTimestamp());
        $item->expiresAfter(self::SECONDS + 60);
        $this->pool->save($item);
    }

    public function isActive(int $restaurantId, string $locale): bool
    {
        $item = $this->pool->getItem(self::key($restaurantId, $locale));
        if (!$item->isHit() || !is_int($item->get())) {
            return false;
        }

        return $this->clock->now()->getTimestamp() < $item->get() + self::SECONDS;
    }

    private static function key(int $restaurantId, string $locale): string
    {
        return 'r' . $restaurantId . '_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $locale);
    }
}
