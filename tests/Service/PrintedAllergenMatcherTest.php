<?php

namespace App\Tests\Service;

use App\Service\PrintedAllergenMatcher;
use PHPUnit\Framework\TestCase;

/**
 * Pairing the allergens pass's answer with the page's dishes: only when the
 * name is unambiguous — a wrong allergen on the wrong dish is worse than none.
 */
final class PrintedAllergenMatcherTest extends TestCase
{
    private const GLUTEN = [['code' => 'gluten', 'presence' => 'contains', 'uncertain' => false]];
    private const SULPHITES = [['code' => 'sulphites', 'presence' => 'contains', 'uncertain' => false]];

    /** @param array<string, list<string>> $sections section name => dish names */
    private static function page(array $sections): array
    {
        $categories = [];
        foreach ($sections as $section => $dishes) {
            $categories[] = ['name' => $section, 'products' => array_map(static fn (string $n) => ['name' => $n, 'price' => 5], $dishes)];
        }

        return ['detected_language' => 'es', 'categories' => $categories];
    }

    /** @return array<string, mixed> "section / dish #i" => its allergens (null: none set) */
    private static function allergensOf(array $page): array
    {
        $out = [];
        foreach ($page['categories'] as $category) {
            foreach ($category['products'] as $i => $product) {
                $out[$category['name'] . ' / ' . $product['name'] . ' #' . $i] = $product['allergens'] ?? null;
            }
        }

        return $out;
    }

    public function testAUniqueNameGetsItsAllergensAndNothingElseChanges(): void
    {
        $page = self::page(['Para picar' => ['Pan de masa madre', 'Pimientos de Padrón']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [['name' => 'Pan de masa madre', 'allergens' => self::GLUTEN]]]);

        self::assertSame(1, $matched);
        self::assertSame(['Para picar / Pan de masa madre #0' => self::GLUTEN, 'Para picar / Pimientos de Padrón #1' => null], self::allergensOf($merged));
        unset($merged['categories'][0]['products'][0]['allergens']);
        self::assertSame($page, $merged, 'only "allergens" is added');
    }

    public function testOnlyCaseAccentsAndSpacesAreForgiven(): void
    {
        $page = self::page(['Postres' => ['Tarta de queso al horno', 'Coulant de chocolate']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [
            ['name' => '  TARTA DE  QUÉSO al horno ', 'allergens' => self::GLUTEN],
            ['name' => 'Coulant de chocolate negro', 'allergens' => self::GLUTEN], // not the same name
            ['name' => 'Coulant', 'allergens' => self::GLUTEN],
        ]]);

        self::assertSame(1, $matched);
        self::assertSame(self::GLUTEN, $merged['categories'][0]['products'][0]['allergens']);
        self::assertArrayNotHasKey('allergens', $merged['categories'][0]['products'][1]);
    }

    public function testSameNameTwiceInTheSameSectionMarksBoth(): void
    {
        // The extraction split one wine per price (Copa / Botella).
        $page = self::page(['Bebidas' => ['Vino blanco de la casa', 'Vino blanco de la casa', 'Café o cortado']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [['name' => 'Vino blanco de la casa', 'allergens' => self::SULPHITES]]]);

        self::assertSame(2, $matched);
        self::assertSame([
            'Bebidas / Vino blanco de la casa #0' => self::SULPHITES,
            'Bebidas / Vino blanco de la casa #1' => self::SULPHITES,
            'Bebidas / Café o cortado #2' => null,
        ], self::allergensOf($merged));
    }

    public function testSameNameInDifferentSectionsMarksNothing(): void
    {
        $page = self::page(['Entrantes' => ['Ensalada de la casa'], 'Menú infantil' => ['Ensalada de la casa', 'Croquetas']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [
            ['name' => 'Ensalada de la casa', 'allergens' => self::GLUTEN],
            ['name' => 'Croquetas', 'allergens' => self::GLUTEN],
        ]]);

        self::assertSame(1, $matched);
        self::assertSame([
            'Entrantes / Ensalada de la casa #0' => null,
            'Menú infantil / Ensalada de la casa #0' => null,
            'Menú infantil / Croquetas #1' => self::GLUTEN,
        ], self::allergensOf($merged));
    }

    public function testTheSameNameTwiceInTheAnswerMarksNothing(): void
    {
        $page = self::page(['Arroces' => ['Arroz negro', 'Arroz del señorito']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [
            ['name' => 'Arroz negro', 'allergens' => self::GLUTEN],
            ['name' => 'arroz negro', 'allergens' => self::SULPHITES],
            ['name' => 'Arroz del señorito', 'allergens' => self::SULPHITES],
        ]]);

        self::assertSame(1, $matched);
        self::assertArrayNotHasKey('allergens', $merged['categories'][0]['products'][0]);
        self::assertSame(self::SULPHITES, $merged['categories'][0]['products'][1]['allergens']);
    }

    public function testANameNotOnThisPageAndMalformedEntriesMarkNothing(): void
    {
        $page = self::page(['Del mar' => ['Lubina salvaje a la espalda']]);

        [$merged, $matched] = PrintedAllergenMatcher::merge($page, ['dishes' => [
            ['name' => 'Pulpo a la brasa', 'allergens' => self::GLUTEN], // on another page
            ['name' => 'Lubina salvaje a la espalda'],                     // no allergens list
            ['allergens' => self::GLUTEN],                                 // no name
            'Lubina salvaje a la espalda',
        ]]);
        [$same, $none] = PrintedAllergenMatcher::merge($page, ['nothing' => true]);

        self::assertSame(0, $matched);
        self::assertSame($page, $merged);
        self::assertSame(0, $none);
        self::assertSame($page, $same);
    }

    public function testDishNamesAreThePageNamesInOrderEachOnce(): void
    {
        $page = self::page(['Bebidas' => ['Vino tinto de la casa', 'Vino tinto de la casa', ' Cava brut '], 'Otros' => ['', 'Café']]);

        self::assertSame(['Vino tinto de la casa', 'Cava brut', 'Café'], PrintedAllergenMatcher::dishNames($page));
        self::assertSame([], PrintedAllergenMatcher::dishNames(['categories' => []]));
    }
}
