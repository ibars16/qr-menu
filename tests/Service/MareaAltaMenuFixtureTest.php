<?php

namespace App\Tests\Service;

use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Entity\Product;
use App\Entity\ProductTag;
use App\Entity\Restaurant;
use App\Enum\AllergenPresence;
use App\Enum\MenuImportPageStatus;
use App\Service\MenuImportAssembler;
use App\Service\PrintedAllergenMatcher;
use App\Service\ProductAllergenResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Full-menu regression test for allergens PRINTED on the menu (the
 * second vision call, MenuAllergenPass): the 2-page "Marea Alta" menu
 * (tests/fixtures/marea_alta.png + marea_alta1.png), which prints
 * "(Alérgenos: gluten, huevos, lácteos)" under most dishes.
 *
 * tests/fixtures/marea_alta.vision.json is the real extraction output
 * stored for those two pages (photo upload, no PDF text), with "allergens"
 * added BY HAND from what each dish prints — the words mapped to
 * config/allergens.yaml's codes, nothing deduced: the page as it must look
 * once the allergens pass is merged in. The test takes the allergens off,
 * builds the allergens pass's answer from them (a FAKE AI answer: each name
 * once) and merges it back with PrintedAllergenMatcher — which must give
 * that same page back, wines included: each wine is twice in "Bebidas"
 * (same section), so both get the sulphites. Everything else is kept as the model returned it,
 * quirks included, so the golden isolates the allergen change: page 2
 * opens with a heading the model invented ("Platos Principales", the
 * section really continues "De la brasa"), each wine comes back once per
 * price (Copa / Botella), and two description lines came back as
 * ingredients.
 *
 * tests/fixtures/marea_alta.expected.json is also the VisionEval golden
 * (MenuEvalCommand), so dishes are compared by name within each category
 * exactly as that command does: one entry per name, the last one wins —
 * the second wine of each pair is the hidden "Repetido" duplicate.
 *
 * None of these dishes gets an allergen from its ingredients (none of
 * "Alcachofa", "judía verde", "pimiento y garrofó", "Cola", "naranja",
 * "limón o tónica" carries one in the Global Library either), so every
 * allergen here comes from the menu itself.
 */
final class MareaAltaMenuFixtureTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function testMareaAltaMenuMatchesFrozenExpectation(): void
    {
        $restaurant = new Restaurant();
        $restaurant->setName('Test Marea Alta Restaurant');
        $restaurant->setSlug('test-marea-alta-restaurant');
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $this->em->persist($restaurant);

        // Normally seeded by DefaultTagSeeder: the menu marks several dishes "Vegano".
        $this->em->persist(new ProductTag($restaurant, 'vegan', true));

        $visionData = json_decode(file_get_contents(__DIR__ . '/../fixtures/marea_alta.vision.json'), true, flags: JSON_THROW_ON_ERROR);

        $batch = new MenuImportBatch($restaurant);
        $this->em->persist($batch);
        foreach ($visionData['pages'] as $pageData) {
            $extraction = ['detected_language' => $pageData['detected_language'], 'categories' => $pageData['categories']];
            [$extraction, $answer, $expectedPage] = self::splitAllergens($extraction);
            [$merged] = PrintedAllergenMatcher::merge($extraction, $answer);
            self::assertSame($expectedPage, $merged, "page {$pageData['position']}: the allergens pass's answer, merged back");

            $page = new MenuImportPage($batch, $pageData['image'], $pageData['position'], hash('sha256', $pageData['image']));
            $page->setStatus(MenuImportPageStatus::EXTRACTED);
            $page->setDetectedLocale($pageData['detected_language']);
            $page->setExtractedData($merged);
            $this->em->persist($page);
            $batch->addPage($page);
        }
        $this->em->flush();

        $result = self::getContainer()->get(MenuImportAssembler::class)->assemble($batch);
        self::assertSame(0, $result->allergensSkipped);
        self::assertSame(47, $result->allergensAssigned, 'one override per printed allergen, wines counted once per entry');

        $expected = json_decode(file_get_contents(__DIR__ . '/../fixtures/marea_alta.expected.json'), true, flags: JSON_THROW_ON_ERROR);

        $products = $this->em->getRepository(Product::class)->findBy(['importBatch' => $batch], ['id' => 'ASC']);
        self::assertCount(36, $products, '33 dishes + the 3 repeated wines');
        $allergenEntries = self::getContainer()->get(ProductAllergenResolver::class)->resolveForProducts($products);

        // category name => dish name => product, in creation order; the last one wins (as MenuEvalCommand).
        $actual = [];
        foreach ($products as $product) {
            $actual[$product->getCategory()->getTranslation('es')->getName()][$product->getTranslation('es')->getName()] = $product;
        }

        self::assertSame(array_column($expected['categories'], 'name'), array_keys($actual), 'categories and their order');

        foreach ($expected['categories'] as $expectedCategory) {
            $actualDishes = $actual[$expectedCategory['name']];
            self::assertSame(array_column($expectedCategory['dishes'], 'name'), array_keys($actualDishes), "dishes of \"{$expectedCategory['name']}\"");

            foreach ($expectedCategory['dishes'] as $expectedDish) {
                $product = $actualDishes[$expectedDish['name']];
                $name = $expectedDish['name'];
                self::assertSame($expectedDish['description'], $product->getTranslation('es')->getDescription(), "description of \"{$name}\"");
                self::assertSame((float) $expectedDish['price'], $product->getBasePriceDecimal(), "price of \"{$name}\"");
                self::assertSame($expectedDish['supplementPrice'], $product->getSupplementPriceDecimal(), "supplement of \"{$name}\"");

                $ingredients = [];
                foreach ($product->getIngredientLinks() as $link) {
                    $ingredients[$link->getPosition()] = $link->getIngredient()->getTranslation('es')?->getName();
                }
                ksort($ingredients);
                self::assertSame($expectedDish['ingredients'], array_values($ingredients), "ingredients of \"{$name}\"");

                $entries = $allergenEntries[$product->getId()] ?? [];
                self::assertSame($expectedDish['allergens'], array_map(static fn (array $e) => $e['allergen']->getCode(), $entries), "allergens of \"{$name}\"");
                foreach ($entries as $entry) {
                    // Straight from the menu: an override, contains, and no note
                    // (the note would show on the public menu and to the Smart Waiter).
                    self::assertSame('override', $entry['source'], "allergen source of \"{$name}\"");
                    self::assertSame(AllergenPresence::CONTAINS, $entry['presence'], "allergen presence of \"{$name}\"");
                    self::assertNull($entry['note'], "allergen note of \"{$name}\"");
                }

                self::assertSame($expectedDish['tags'], array_map(static fn ($tag) => $tag->getCode(), $product->getTags()->toArray()), "tags of \"{$name}\"");
            }
        }
    }

    /**
     * @return array{0: array, 1: array, 2: array} [the extraction without
     *   "allergens", the allergens pass's fake answer (each name once), the
     *   page as it must be after the merge (no "allergens" key where none was printed)]
     */
    private static function splitAllergens(array $page): array
    {
        $answer = ['dishes' => []];
        $named = [];
        $expected = $page;
        foreach ($page['categories'] as $ci => $category) {
            foreach ($category['products'] as $pi => $product) {
                $allergens = $product['allergens'];
                unset($page['categories'][$ci]['products'][$pi]['allergens']);
                if ($allergens === []) {
                    unset($expected['categories'][$ci]['products'][$pi]['allergens']);
                } elseif (!isset($named[$product['name']])) {
                    $named[$product['name']] = true;
                    $answer['dishes'][] = ['name' => $product['name'], 'allergens' => $allergens];
                }
            }
        }

        return [$page, $answer, $expected];
    }
}
