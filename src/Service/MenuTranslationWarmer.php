<?php

namespace App\Service;

use App\Entity\Category;
use App\Entity\Restaurant;
use App\Repository\ProductRepository;

/**
 * What the loading screen translates, in one place, so the public menu
 * (MenuController::show() / warmTranslations()) and the background
 * completion (app:translations:complete) do exactly the same thing:
 *
 * - hasAnyMissing(): does $locale still miss anything — the check that
 *   decides whether the loading screen shows.
 * - warm(): translate it, in the loading screen's order — owner texts,
 *   categories, tags, dishes, ingredient names last — through the same
 *   services and AI chain. Only what's missing; each batch stores as it
 *   goes; no batch starts once $deadline has passed. A failed batch just
 *   stays missing.
 *
 * Neither takes the WarmTranslationLock nor checks AiAccess: the callers do.
 */
final class MenuTranslationWarmer
{
    public function __construct(
        private readonly ProductRepository           $productRepo,
        private readonly ProductTranslationService   $productTranslationService,
        private readonly CategoryTranslationService  $categoryTranslationService,
        private readonly OwnerTextTranslationService $ownerTextTranslationService,
        private readonly TagTranslationService       $tagTranslationService,
    ) {}

    /**
     * Owner texts sit outside the default-language check: an ingredient
     * with only an English name is translated into the default language
     * too (see OwnerTextTranslationService).
     *
     * @param Category[] $activeCategories the restaurant's active categories
     */
    public function hasAnyMissing(Restaurant $restaurant, string $locale, array $activeCategories, ?string $cacheKeyPrefix = null): bool
    {
        return ($locale !== $restaurant->getDefaultLanguage()
                && ($this->productRepo->hasAnyMissingTranslation($restaurant, $locale)
                    || $this->categoryTranslationService->hasAnyMissing($restaurant, $activeCategories, $locale, $cacheKeyPrefix)
                    || $this->tagTranslationService->hasAnyMissing($restaurant, $locale, $cacheKeyPrefix)))
            || $this->ownerTextTranslationService->hasAnyMissing($restaurant, $locale);
    }

    public function warm(Restaurant $restaurant, string $locale, TranslationDeadline $deadline): void
    {
        // Owner texts first: few, short, at the top of the menu.
        $this->ownerTextTranslationService->translateMissingTexts($restaurant, $locale, $deadline);

        $this->categoryTranslationService->resolveForMenu(
            $restaurant,
            $restaurant->getCategories()->filter(fn($c) => $c->isActive())->toArray(),
            $locale,
            deadline: $deadline,
        );

        // Tags: every tag still missing in $locale, batch by batch.
        $this->tagTranslationService->translateMissing($restaurant, $locale, $deadline);

        $this->productTranslationService->resolveForMenu(
            $restaurant,
            array_values(array_filter($this->productRepo->findActiveForRestaurant($restaurant), static fn ($p) => $p->isShownOnMenu())),
            $locale,
            $deadline,
        );

        // Last: ingredient names, seen only in a dish's detail.
        $this->ownerTextTranslationService->translateMissingIngredientNames($restaurant, $locale, $deadline);
    }
}
