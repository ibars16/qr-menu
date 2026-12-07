<?php

namespace App\Service;

/**
 * Pairs the allergens pass's answer ({"dishes": [{"name", "allergens"}]},
 * MenuAllergenPromptBuilder) with the dishes of the SAME page's extraction
 * ({"categories": [{"name", "products": [...]}]}) and writes each match as
 * that product's "allergens" — which MenuImportAssembler then validates and
 * saves. A wrong allergen on the wrong dish is worse than none, so a name
 * only counts when it's unambiguous:
 *
 * - compared by MenuImportAssembler::duplicateKey() (case, accents and
 *   spaces only — never "similar" names);
 * - the name is on exactly one dish of the page → that dish;
 * - on several dishes, all in the SAME section (the extraction split one
 *   dish per price: "Copa" / "Botella") → all of them, same allergens;
 * - in different sections, or not on the page at all → nothing;
 * - the answer gives the same name twice → nothing for that name.
 *
 * Pure: no AI, no database.
 */
final class PrintedAllergenMatcher
{
    /** The page's dish names in order, each once — what the allergens pass is asked about. */
    public static function dishNames(array $pageData): array
    {
        $names = [];
        foreach (self::categories($pageData) as $category) {
            foreach (self::products($category) as $product) {
                $name = trim((string) ($product['name'] ?? ''));
                if ($name !== '' && !in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * $pageData with "allergens" set on the matched products; nothing else changes.
     *
     * @return array{0: array, 1: int} [the page data, how many products got allergens]
     */
    public static function merge(array $pageData, array $answer): array
    {
        /** @var array<string, list<array{0: int, 1: int}>> $where duplicateKey => [category index, product index] */
        $where = [];
        foreach (self::categories($pageData) as $ci => $category) {
            foreach (self::products($category) as $pi => $product) {
                $key = MenuImportAssembler::duplicateKey(trim((string) ($product['name'] ?? '')));
                if ($key !== '') {
                    $where[$key][] = [$ci, $pi];
                }
            }
        }

        $answered = [];
        foreach (is_array($answer['dishes'] ?? null) ? $answer['dishes'] : [] as $dish) {
            if (!is_array($dish) || !is_string($dish['name'] ?? null) || !is_array($dish['allergens'] ?? null)) {
                continue;
            }
            $key = MenuImportAssembler::duplicateKey(trim($dish['name']));
            if ($key !== '') {
                $answered[$key][] = $dish['allergens'];
            }
        }

        $matched = 0;
        foreach ($answered as $key => $allergenLists) {
            if (count($allergenLists) !== 1) {
                continue; // the same name twice in the answer: which one is right?
            }
            $places = $where[$key] ?? [];
            if ($places === [] || count(array_unique(array_column($places, 0))) !== 1) {
                continue; // not on this page, or in different sections
            }
            foreach ($places as [$ci, $pi]) {
                $pageData['categories'][$ci]['products'][$pi]['allergens'] = $allergenLists[0];
                $matched++;
            }
        }

        return [$pageData, $matched];
    }

    private static function categories(array $pageData): array
    {
        return is_array($pageData['categories'] ?? null) ? array_filter($pageData['categories'], 'is_array') : [];
    }

    private static function products(array $category): array
    {
        return is_array($category['products'] ?? null) ? array_filter($category['products'], 'is_array') : [];
    }
}
