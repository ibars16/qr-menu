<?php

namespace App\Tests\Service;

use App\Entity\Allergen;
use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Entity\Product;
use App\Entity\Restaurant;
use App\Enum\MenuImportPageStatus;
use App\Service\MenuImportAssembler;
use App\Service\MenuImportAssemblyResult;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Allergens printed on the menu ("allergens", MenuVisionPromptBuilder rule
 * 13) → ProductAllergenOverride rows, with a fake vision answer (no AI):
 * only certain entries with a known code and presence contains /
 * may_contain; contains beats may_contain; never free_from; no note; an
 * answer without the field (every import before it existed) changes nothing.
 */
final class MenuImportAssemblerAllergensTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        // The allergen table may already be seeded (app:allergens:seed) — reuse it.
        foreach (['gluten' => 0, 'eggs' => 2, 'fish' => 3, 'milk' => 6, 'nuts' => 7] as $code => $position) {
            if ($this->em->getRepository(Allergen::class)->findOneBy(['code' => $code]) === null) {
                $allergen = new Allergen();
                $allergen->setCode($code);
                $allergen->setPosition($position);
                $this->em->persist($allergen);
            }
        }
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $dishes dish name => its "allergens" value (or null: no field at all)
     * @return array{0: MenuImportAssemblyResult, 1: array<string, Product>}
     */
    private function import(array $dishes): array
    {
        $restaurant = new Restaurant();
        $restaurant->setName('Test Allergens Restaurant');
        $restaurant->setSlug('test-allergens-' . bin2hex(random_bytes(4)));
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $this->em->persist($restaurant);

        $products = [];
        foreach ($dishes as $name => $allergens) {
            $dish = [
                'name' => $name, 'name_uncertain' => false, 'description' => null, 'description_uncertain' => false,
                'price' => 9.5, 'price_uncertain' => false, 'supplement_price' => null, 'recommended' => false,
                'ingredients' => [], 'dietary_markers' => [],
            ];
            if ($allergens !== null) {
                $dish['allergens'] = $allergens;
            }
            $products[] = $dish;
        }

        $batch = new MenuImportBatch($restaurant);
        $this->em->persist($batch);
        $page = new MenuImportPage($batch, 'test.jpg', 0, hash('sha256', uniqid()));
        $page->setStatus(MenuImportPageStatus::EXTRACTED);
        $page->setDetectedLocale('es');
        $page->setExtractedData(['detected_language' => 'es', 'categories' => [['name' => 'Platos', 'products' => $products]]]);
        $this->em->persist($page);
        $batch->addPage($page);
        $this->em->flush();

        $result = self::getContainer()->get(MenuImportAssembler::class)->assemble($batch);

        $byName = [];
        foreach ($this->em->getRepository(Product::class)->findBy(['importBatch' => $batch]) as $product) {
            $byName[$product->getTranslation('es')->getName()] = $product;
        }

        return [$result, $byName];
    }

    /** @return array<string, string> allergen code => presence, of the dish's overrides */
    private static function overrides(Product $product): array
    {
        $out = [];
        foreach ($product->getAllergenOverrides() as $override) {
            self::assertNull($override->getNote(), 'never a note: it would show on the public menu');
            self::assertNull($override->getSetBy());
            $out[$override->getAllergen()->getCode()] = $override->getPresence()->value;
        }
        ksort($out);

        return $out;
    }

    private static function entry(string $code, string $presence = 'contains', mixed $uncertain = false): array
    {
        return ['code' => $code, 'presence' => $presence, 'uncertain' => $uncertain];
    }

    public function testPrintedAllergensBecomeOverridesOfTheirOwnDishOnly(): void
    {
        [$result, $dishes] = $this->import([
            'Croquetas' => [self::entry('gluten'), self::entry('eggs'), self::entry('milk')],
            'Pimientos de Padrón' => [],
            'Lubina' => [self::entry('fish')],
        ]);

        self::assertSame(['eggs' => 'contains', 'gluten' => 'contains', 'milk' => 'contains'], self::overrides($dishes['Croquetas']));
        self::assertSame([], self::overrides($dishes['Pimientos de Padrón']));
        self::assertSame(['fish' => 'contains'], self::overrides($dishes['Lubina']));
        self::assertSame(4, $result->allergensAssigned);
        self::assertSame(0, $result->allergensSkipped);
    }

    public function testTracesAreMayContainAndContainsAlwaysWins(): void
    {
        [, $dishes] = $this->import([
            'Tarta' => [self::entry('nuts', 'may_contain')],
            'Coulant' => [self::entry('milk', 'may_contain'), self::entry('milk')],
            'Torrija' => [self::entry('eggs'), self::entry('eggs', 'may_contain')],
        ]);

        self::assertSame(['nuts' => 'may_contain'], self::overrides($dishes['Tarta']));
        self::assertSame(['milk' => 'contains'], self::overrides($dishes['Coulant']));
        self::assertSame(['eggs' => 'contains'], self::overrides($dishes['Torrija']));
    }

    public function testAnythingInDoubtIsDropped(): void
    {
        [$result, $dishes] = $this->import([
            'Plato' => [
                self::entry('gluten', 'contains', true),      // uncertain
                ['code' => 'eggs', 'presence' => 'contains'], // no "uncertain": false
                self::entry('milk', 'contains', null),
                self::entry('pork'),                          // not an allergen of the app
                self::entry('lácteos'),                       // a word, not a code
                self::entry('fish', 'free_from'),             // only the owner sets free_from
                self::entry('nuts', 'maybe'),
                ['code' => 'gluten', 'uncertain' => false],   // no presence
                'gluten',
            ],
            'Pan' => [self::entry(' GLUTEN ')],               // casing / spaces only
        ]);

        self::assertSame([], self::overrides($dishes['Plato']));
        self::assertSame(['gluten' => 'contains'], self::overrides($dishes['Pan']));
        self::assertSame(9, $result->allergensSkipped);
        self::assertSame(1, $result->allergensAssigned);
    }

    public function testAnAnswerWithoutTheFieldChangesNothing(): void
    {
        [$result, $dishes] = $this->import(['Sopa' => null, 'Ensalada' => 'not a list']);

        self::assertSame([], self::overrides($dishes['Sopa']));
        self::assertSame([], self::overrides($dishes['Ensalada']));
        self::assertSame(0, $result->allergensAssigned);
        self::assertSame(0, $result->allergensSkipped);
        self::assertSame(1.0, $dishes['Sopa']->getAiConfidence());
    }

    public function testAnUncertainAllergenLowersTheConfidence(): void
    {
        [, $dishes] = $this->import(['Plato' => [self::entry('gluten', 'contains', true)]]);

        // name and price certain, the allergen not: 2 of 3.
        self::assertEqualsWithDelta(2 / 3, $dishes['Plato']->getAiConfidence(), 0.001);
    }
}
