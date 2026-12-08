<?php

namespace App\Service;

use App\Entity\Category;
use App\Entity\OwnerTextTranslation;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Repository\OwnerTextTranslationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Translates the owner's free texts that have no translation table of their
 * own: the tagline, multiprice labels (base + variants), set-menu
 * descriptions and set-menu section labels. Never the restaurant's name or
 * address — those are data, not copy.
 *
 * - translateMissingTexts() / translateMissingIngredientNames(): every
 *   owner text (TEXT_BATCH per AI call) / ingredient name (NAME_BATCH)
 *   still missing, through the dish translator (ProductTranslatorInterface
 *   — same model chain and verifyAndFix() second pass). Two calls so the
 *   loading screen can do the owner texts FIRST (few, short, at the top of
 *   the menu: tagline, price labels) and the ingredient names LAST (seen
 *   only in a dish's detail). Only ever called from
 *   MenuController::warmTranslations(), i.e. behind the loading screen —
 *   never from a menu render, never through the queue.
 * - primeForMenu() + text(): the render side. One query loads every
 *   translation the menu needs; text() never calls the AI.
 *
 * Rows are keyed by the source text's hash (see OwnerTextTranslation), so an
 * edited text simply counts as missing again.
 *
 * Ingredient names ride in the same batch (collectIngredientSources()): the
 * names of the visible dishes' ingredients, global and private, that have
 * no native name in the locale (Product::ingredientTranslationSource()).
 * Their translations live ONLY here — never in ingredient_translation /
 * global_ingredient_translation, which the admin's name matching
 * (findExistingByNameAnyLocale / findUnambiguousByName) and therefore allergen assignment read.
 * Unlike the owner texts, an ingredient's source may be English, and an
 * English-only one is translated into the default language too.
 */
final class OwnerTextTranslationService implements ResetInterface
{
    /** Owner texts per AI call (a set-menu description can be long) — like dishes. */
    public const TEXT_BATCH = 25;
    /** Ingredient names per AI call — like category and tag names. */
    public const NAME_BATCH = 60;

    /** @var array<string, string> source hash => translation, for the menu being rendered */
    private array $primed = [];

    private ?string $primedSourceLocale = null;

    public function __construct(
        private readonly OwnerTextTranslationRepository $repository,
        private readonly ProductTranslatorInterface     $translator,
        private readonly LoggerInterface                $logger,
        private readonly EntityManagerInterface         $em,
    ) {}

    /**
     * Every distinct owner text the public menu shows, in the restaurant's
     * default language — same visibility rules as standard/show.html.twig
     * and _set_menu.html.twig (active categories, active dishes, a base
     * label only where the price-stack renders it).
     *
     * @return string[]
     */
    public function collectTexts(Restaurant $restaurant): array
    {
        $texts = [$restaurant->getTagline()];

        foreach ($restaurant->getCategories() as $category) {
            /** @var Category $category */
            if (!$category->isActive()) {
                continue;
            }

            if ($category->isFixedPriceMenu()) {
                if (!$category->hasActiveMenuDishes()) {
                    continue;
                }
                $texts[] = $category->getMenuDescription();
                foreach ($category->getActiveSectionsWithProducts() as $entry) {
                    if (count($entry['products']) > 0) {
                        $texts[] = $entry['section']->getLabel();
                    }
                }
                continue;
            }

            foreach ($category->getActiveProductsSorted() as $product) {
                if (!$product->hasPriceVariants()) {
                    continue;
                }
                $texts[] = $product->getBasePriceLabel();
                foreach ($product->getPriceVariants() as $variant) {
                    $texts[] = $variant->getLabel();
                }
            }
        }

        $texts = array_map(static fn (?string $t) => trim((string) $t), $texts);

        return array_values(array_unique(array_filter($texts, static fn (string $t) => $t !== '')));
    }

    /**
     * The [sourceLocale, text] pairs the visible dishes' ingredients need
     * translated into $locale (see Product::ingredientTranslationSource()),
     * deduplicated.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function collectIngredientSources(Restaurant $restaurant, string $locale): array
    {
        return $this->ingredientSources($this->visibleProducts($restaurant), $locale, $restaurant->getDefaultLanguage());
    }

    /** True when at least one owner text or ingredient name has no translation into $locale yet. */
    public function hasAnyMissing(Restaurant $restaurant, string $locale): bool
    {
        return $this->missingSources($restaurant, $locale) !== [];
    }

    /**
     * Translates every missing owner text (tagline, price labels, set-menu
     * texts) into $locale, TEXT_BATCH per AI call, storing each batch that
     * works and bumping the menu content version after it. A failed,
     * cut-off or partial AI answer just leaves those texts missing, and no
     * batch starts once $deadline has passed — the menu shows the original
     * meanwhile, and the next loading screen tries again for what's left.
     */
    public function translateMissingTexts(Restaurant $restaurant, string $locale, ?TranslationDeadline $deadline = null): void
    {
        $this->translateInBatches($restaurant, $locale, $this->splitMissing($restaurant, $locale)[0], self::TEXT_BATCH, $deadline);
    }

    /** Same, for the visible dishes' ingredient names (NAME_BATCH per AI call). */
    public function translateMissingIngredientNames(Restaurant $restaurant, string $locale, ?TranslationDeadline $deadline = null): void
    {
        $this->translateInBatches($restaurant, $locale, $this->splitMissing($restaurant, $locale)[1], self::NAME_BATCH, $deadline);
    }

    /**
     * The missing [sourceLocale, text] pairs, split into owner texts and
     * ingredient names — the same pair can't be both: allSources() lists it
     * once, as an owner text.
     *
     * @return array{0: list<array{0: string, 1: string}>, 1: list<array{0: string, 1: string}>}
     */
    private function splitMissing(Restaurant $restaurant, string $locale): array
    {
        $missing = $this->missingSources($restaurant, $locale);
        $ownerTextHashes = [];
        if ($missing !== [] && $locale !== $restaurant->getDefaultLanguage()) {
            foreach ($this->collectTexts($restaurant) as $text) {
                $ownerTextHashes[OwnerTextTranslation::hash($restaurant->getDefaultLanguage(), $text)] = true;
            }
        }
        $texts = $names = [];
        foreach ($missing as [$sourceLocale, $text]) {
            if (isset($ownerTextHashes[OwnerTextTranslation::hash($sourceLocale, $text)])) {
                $texts[] = [$sourceLocale, $text];
            } else {
                $names[] = [$sourceLocale, $text];
            }
        }

        return [$texts, $names];
    }

    /** @param list<array{0: string, 1: string}> $sources [sourceLocale, text] pairs */
    private function translateInBatches(Restaurant $restaurant, string $locale, array $sources, int $size, ?TranslationDeadline $deadline): void
    {
        foreach (array_chunk($sources, $size) as $batch) {
            if ($deadline !== null && !$deadline->startBatch()) {
                $this->logger->info('Owner text translation: out of time (or of call budget), the rest is left for the next visit.', [
                    'restaurantId' => $restaurant->getId(),
                    'locale'       => $locale,
                ]);
                break;
            }
            $this->translateBatch($restaurant, $locale, $batch);
        }
    }

    /** @param list<array{0: string, 1: string}> $batch [sourceLocale, text] pairs */
    private function translateBatch(Restaurant $restaurant, string $locale, array $batch): void
    {
        $source        = [];
        $sourceLocales = [];
        foreach ($batch as $i => [$sourceLocale, $text]) {
            $source[$i]        = ['name' => $text, 'description' => null];
            $sourceLocales[$i] = $sourceLocale;
        }

        try {
            $translated = $this->translator->translate($source, $locale, $sourceLocales);
        } catch (\Throwable $e) {
            $this->logger->warning('Owner text translation batch failed; originals are shown meanwhile.', [
                'restaurantId' => $restaurant->getId(),
                'locale'       => $locale,
                'exception'    => $e,
            ]);

            return;
        }

        // ON CONFLICT DO NOTHING (see the repository): a row a concurrent
        // loading screen already stored for the same text is just skipped.
        $stored = false;
        foreach ($batch as $i => [$sourceLocale, $text]) {
            $result = trim((string) ($translated[$i]['name'] ?? ''));
            if ($result !== '') {
                $stored = $this->repository->insertIfMissing($restaurant, $locale, $sourceLocale, $text, $result) || $stored;
            }
        }

        if ($stored) {
            $restaurant->bumpMenuContentVersion();
            $this->em->flush();
        }
    }

    /** Loads, in one query, every translation the menu about to render needs. Never calls the AI. */
    public function primeForMenu(Restaurant $restaurant, string $locale): void
    {
        $this->primedSourceLocale = $restaurant->getDefaultLanguage();
        $this->primed = $this->repository->findTranslatedByHash($restaurant, $locale, array_map(
            static fn (array $source) => OwnerTextTranslation::hash($source[0], $source[1]),
            $this->allSources($restaurant, $locale),
        ));
    }

    /** The primed translation of $text, or null (not primed, source locale, or not translated yet). */
    public function translationOf(string $text): ?string
    {
        if ($this->primedSourceLocale === null) {
            return null;
        }

        return $this->primed[OwnerTextTranslation::hash($this->primedSourceLocale, trim($text))] ?? null;
    }

    /**
     * The primed menu's ingredient dictionary, for Product::getIngredientNames().
     *
     * @return \Closure(string, string): ?string
     */
    public function primedIngredientDictionary(): \Closure
    {
        return fn (string $sourceLocale, string $text): ?string => $this->primed[OwnerTextTranslation::hash($sourceLocale, $text)] ?? null;
    }

    /**
     * An ingredient dictionary for $products in $locale, loaded in one query
     * — for callers outside the menu render (Smart Waiter). Never calls the AI.
     *
     * @param  Product[] $products
     * @return \Closure(string, string): ?string
     */
    public function ingredientDictionary(Restaurant $restaurant, string $locale, array $products): \Closure
    {
        $found = $this->repository->findTranslatedByHash($restaurant, $locale, array_map(
            static fn (array $source) => OwnerTextTranslation::hash($source[0], $source[1]),
            $this->ingredientSources($products, $locale, $restaurant->getDefaultLanguage()),
        ));

        return static fn (string $sourceLocale, string $text): ?string => $found[OwnerTextTranslation::hash($sourceLocale, $text)] ?? null;
    }

    /** The source language of the primed menu (what an untranslated text is written in). */
    public function sourceLocale(): ?string
    {
        return $this->primedSourceLocale;
    }

    public function reset(): void
    {
        $this->primed = [];
        $this->primedSourceLocale = null;
    }

    /**
     * Owner texts (only when $locale isn't the default language) plus
     * ingredient names, as [sourceLocale, text] pairs.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function allSources(Restaurant $restaurant, string $locale): array
    {
        $defaultLocale = $restaurant->getDefaultLanguage();
        $sources = $locale === $defaultLocale
            ? []
            : array_map(static fn (string $text) => [$defaultLocale, $text], $this->collectTexts($restaurant));

        $seen = [];
        foreach ($sources as [$sourceLocale, $text]) {
            $seen[OwnerTextTranslation::hash($sourceLocale, $text)] = true;
        }
        foreach ($this->collectIngredientSources($restaurant, $locale) as $source) {
            if (!isset($seen[OwnerTextTranslation::hash($source[0], $source[1])])) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    /** @return list<array{0: string, 1: string}> the [sourceLocale, text] pairs with no translation into $locale yet */
    private function missingSources(Restaurant $restaurant, string $locale): array
    {
        $sources = $this->allSources($restaurant, $locale);
        $found = $this->repository->findTranslatedByHash($restaurant, $locale, array_map(
            static fn (array $source) => OwnerTextTranslation::hash($source[0], $source[1]),
            $sources,
        ));

        return array_values(array_filter(
            $sources,
            static fn (array $source) => !isset($found[OwnerTextTranslation::hash($source[0], $source[1])]),
        ));
    }

    /**
     * @param  Product[] $products
     * @return list<array{0: string, 1: string}>
     */
    private function ingredientSources(array $products, string $locale, string $defaultLocale): array
    {
        $sources = [];
        foreach ($products as $product) {
            foreach ($product->getOrderedIngredients() as $ingredient) {
                $source = Product::ingredientTranslationSource($ingredient, $locale, $defaultLocale);
                if ($source !== null) {
                    $sources[OwnerTextTranslation::hash($source[0], $source[1])] = $source;
                }
            }
        }

        return array_values($sources);
    }

    /**
     * The dishes the public menu shows — same visibility rules as
     * collectTexts() (active categories, active dishes, a set menu only
     * with active dishes).
     *
     * @return Product[]
     */
    private function visibleProducts(Restaurant $restaurant): array
    {
        $products = [];

        foreach ($restaurant->getCategories() as $category) {
            /** @var Category $category */
            if (!$category->isActive()) {
                continue;
            }

            if ($category->isFixedPriceMenu()) {
                if (!$category->hasActiveMenuDishes()) {
                    continue;
                }
                foreach ($category->getActiveSectionsWithProducts() as $entry) {
                    foreach ($entry['products'] as $product) {
                        $products[] = $product;
                    }
                }
                continue;
            }

            foreach ($category->getActiveProductsSorted() as $product) {
                $products[] = $product;
            }
        }

        return $products;
    }
}
