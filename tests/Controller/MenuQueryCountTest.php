<?php

namespace App\Tests\Controller;

use App\Entity\Allergen;
use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\GlobalIngredient;
use App\Entity\GlobalIngredientAllergen;
use App\Entity\GlobalIngredientTranslation;
use App\Entity\Ingredient;
use App\Entity\IngredientAllergen;
use App\Entity\IngredientTranslation;
use App\Entity\Product;
use App\Entity\ProductAllergenOverride;
use App\Entity\ProductGlobalIngredient;
use App\Entity\ProductIngredient;
use App\Entity\ProductPriceVariant;
use App\Entity\ProductTag;
use App\Entity\ProductTagTranslation;
use App\Entity\ProductTranslation;
use App\Entity\Restaurant;
use App\Entity\User;
use App\Enum\AllergenPresence;
use App\Service\CurrencyConverter;
use App\Service\MenuContextBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Guard against N+1 queries on the three screens that walk a whole menu:
 * the public menu (MenuController::renderMenu()), the Smart Waiter's menu
 * context (MenuContextBuilder::build(), run on every chat message) and the
 * owner's Carta (/admin/menu).
 *
 * The main assertion is scale-invariance: the same menu shape with 5 dishes
 * and with 25 (5× the categories, ingredients, variants, overrides) must
 * run exactly the same number of queries — any per-dish or per-category
 * query makes them differ, however small. On top, a fixed ceiling with the
 * caches empty (the worst case: a menu's first visit after an edit).
 *
 * Every dish carries what the menu actually reads per dish: an es name,
 * two tags, a price variant (every other dish), two private ingredients
 * and one global ingredient (each with an allergen) and an allergen
 * override; every fifth dish is hidden (inactive). The visitor asks for
 * USD, a currency other than the restaurant's, so every price goes
 * through CurrencyConverter. Everything is in es so nothing is sent to
 * the AI. No set menus (that feature is
 * gone). Runs against qrmenu_test.
 */
final class MenuQueryCountTest extends WebTestCase
{
    /** Worst case, caches empty. */
    private const MENU_MAX_QUERIES = 30;
    private const WAITER_CONTEXT_MAX_QUERIES = 25;
    private const ADMIN_MENU_MAX_QUERIES = 25;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var list<int> */
    private array $restaurantIds = [];
    /** @var list<int> */
    private array $globalIngredientIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        foreach ($this->restaurantIds as $id) {
            $restaurant = $this->em->getRepository(Restaurant::class)->find($id);
            if (!$restaurant) {
                continue;
            }
            foreach ($this->em->getRepository(User::class)->findBy(['restaurant' => $restaurant]) as $user) {
                $this->em->remove($user);
            }
            foreach ($this->em->getRepository(Category::class)->findBy(['restaurant' => $restaurant]) as $category) {
                foreach ($this->em->getRepository(Product::class)->findBy(['category' => $category]) as $product) {
                    $this->em->remove($product);
                }
                $this->em->remove($category);
            }
            $this->em->flush();
            foreach ($this->em->getRepository(Ingredient::class)->findBy(['restaurant' => $restaurant]) as $ingredient) {
                $this->em->remove($ingredient);
            }
            foreach ($this->em->getRepository(ProductTag::class)->findBy(['restaurant' => $restaurant]) as $tag) {
                $this->em->remove($tag);
            }
            $this->em->remove($restaurant);
            $this->em->flush();
        }
        foreach ($this->globalIngredientIds as $id) {
            $globalIngredient = $this->em->getRepository(GlobalIngredient::class)->find($id);
            if ($globalIngredient) {
                $this->em->remove($globalIngredient);
            }
        }
        $this->em->flush();

        parent::tearDown();
    }

    public function testPublicMenuQueryCountDoesNotGrowWithTheMenu(): void
    {
        $small = $this->publicMenuQueries($this->makeMenu(5));
        $large = $this->publicMenuQueries($this->makeMenu(25));

        self::assertSame($small, $large, "carta: {$small} consultas con 5 platos, {$large} con 25");
        self::assertLessThanOrEqual(self::MENU_MAX_QUERIES, $large, "carta con la caché vacía: {$large} consultas");
    }

    public function testWaiterMenuContextQueryCountDoesNotGrowWithTheMenu(): void
    {
        $small = $this->waiterContextQueries($this->makeMenu(5));
        $large = $this->waiterContextQueries($this->makeMenu(25));

        self::assertSame($small, $large, "camarero: {$small} consultas con 5 platos, {$large} con 25");
        self::assertLessThanOrEqual(self::WAITER_CONTEXT_MAX_QUERIES, $large, "camarero: {$large} consultas");
    }

    public function testAdminMenuQueryCountDoesNotGrowWithTheMenu(): void
    {
        $small = $this->adminMenuQueries($this->makeMenu(5));
        $large = $this->adminMenuQueries($this->makeMenu(25));

        self::assertSame($small, $large, "/admin/menu: {$small} consultas con 5 platos, {$large} con 25");
        self::assertLessThanOrEqual(self::ADMIN_MENU_MAX_QUERIES, $large, "/admin/menu: {$large} consultas");
    }

    private function publicMenuQueries(Restaurant $restaurant): int
    {
        $slug = $restaurant->getSlug();
        $this->em->clear();
        $this->emptyCaches();

        $this->client->enableProfiler();
        $this->client->request('GET', "/r/{$slug}?lang=es&currency=USD");
        self::assertResponseIsSuccessful();
        // The menu itself, not the translating/loading screen.
        self::assertStringContainsString('Plato 1 ', $this->client->getResponse()->getContent());

        return $this->client->getProfile()->getCollector('db')->getQueryCount();
    }

    private function waiterContextQueries(Restaurant $restaurant): int
    {
        $id = $restaurant->getId();
        $this->em->clear();
        $restaurant = $this->em->getRepository(Restaurant::class)->find($id);
        $this->emptyCaches();

        $debugData = static::getContainer()->get('doctrine.debug_data_holder');
        $context = static::getContainer()->get(MenuContextBuilder::class)->build($restaurant, 'es', 'USD');
        $count = count($debugData->getData()['default'] ?? []);

        self::assertNotEmpty($context['categories']);

        return $count;
    }

    private function adminMenuQueries(Restaurant $restaurant): int
    {
        $ownerId = $this->makeOwner($restaurant);
        $this->client->loginUser($this->em->getRepository(User::class)->find($ownerId));
        // So the session's user is reloaded from the database on every
        // measured request (as in real life), not served from memory on a
        // test's first one.
        $this->em->clear();
        $this->emptyCaches();

        $this->client->enableProfiler();
        $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Plato 1 ', $this->client->getResponse()->getContent());

        return $this->client->getProfile()->getCollector('db')->getQueryCount();
    }

    /**
     * Also forgets every query logged so far (the profiler's db collector
     * reports everything since the kernel booted, which on a test's first
     * request would include the fixture's own INSERTs) and the exchange
     * rates CurrencyConverter keeps in memory, as a new request would.
     */
    private function emptyCaches(): void
    {
        static::getContainer()->get('doctrine.debug_data_holder')->reset();
        static::getContainer()->get(CurrencyConverter::class)->reset();
        static::getContainer()->get('doctrine.result_cache_pool')->clear();
        static::getContainer()->get('cache.app')->clear();
    }

    /** $dishCount dishes, five per category. */
    private function makeMenu(int $dishCount): Restaurant
    {
        $restaurant = new Restaurant();
        $restaurant->setName('Query Count ' . $dishCount);
        $restaurant->setSlug('query-count-test-' . uniqid());
        $restaurant->setPrimaryColor('#000000');
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $restaurant->setTheme('maison');
        $this->em->persist($restaurant);

        $tags = [];
        foreach (['vegetarian' => 'Vegetariano', 'spicy' => 'Picante', 'chef' => 'Del chef'] as $code => $name) {
            $tag = new ProductTag($restaurant, $code, $code === 'vegetarian');
            $translation = new ProductTagTranslation();
            $translation->setLocale('es');
            $translation->setName($name);
            $tag->addTranslation($translation);
            $restaurant->addProductTag($tag);
            $this->em->persist($tag);
            $this->em->persist($translation);
            $tags[] = $tag;
        }

        $allergens = array_values(array_filter(
            [$this->allergen('gluten'), $this->allergen('milk'), $this->allergen('eggs'), $this->allergen('fish')]
        ));

        $category = null;
        for ($i = 1; $i <= $dishCount; ++$i) {
            if (($i - 1) % 5 === 0) {
                $category = new Category();
                $category->setActive(true);
                $category->setPosition(intdiv($i - 1, 5));
                $restaurant->addCategory($category);
                $this->em->persist($category);
                $ct = new CategoryTranslation();
                $ct->setLocale('es');
                $ct->setName('Categoría ' . intdiv($i + 4, 5));
                $category->addTranslation($ct);
                $this->em->persist($ct);
            }

            $product = new Product();
            $product->setBasePrice(1000 + $i);
            // Every fifth dish hidden: the Smart Waiter still reads a hidden
            // dish's ingredients (OwnerTextTranslationService::ingredientDictionary()).
            $product->setActive($i % 5 !== 0);
            $product->setPosition($i);
            $category->addProduct($product);
            $product->addTag($tags[$i % 3]);
            $product->addTag($tags[($i + 1) % 3]);
            $this->em->persist($product);

            $pt = new ProductTranslation();
            $pt->setLocale('es');
            $pt->setName('Plato ' . $i . ' de prueba');
            $pt->setDescription('Descripción del plato ' . $i);
            $product->addTranslation($pt);
            $this->em->persist($pt);

            if ($i % 2 === 0) {
                $variant = new ProductPriceVariant();
                $variant->setLabel('Ración');
                $variant->setPrice(1800 + $i);
                $variant->setPosition(0);
                $product->addPriceVariant($variant);
                $this->em->persist($variant);
            }

            for ($k = 0; $k < 2; ++$k) {
                $link = new ProductIngredient();
                $link->setIngredient($this->makeIngredient($restaurant, "Ingrediente {$i}.{$k}", $allergens[($i + $k) % count($allergens)]));
                $link->setPosition($k);
                $product->addIngredientLink($link);
                $this->em->persist($link);
            }

            $globalLink = new ProductGlobalIngredient();
            $globalLink->setGlobalIngredient($this->makeGlobalIngredient("Global {$i}", $allergens[$i % count($allergens)]));
            $globalLink->setPosition(2);
            $product->addGlobalIngredientLink($globalLink);
            $this->em->persist($globalLink);

            $override = new ProductAllergenOverride();
            $override->setAllergen($allergens[($i + 2) % count($allergens)]);
            $override->setPresence(AllergenPresence::MAY_CONTAIN);
            $product->addAllergenOverride($override);
            $this->em->persist($override);
        }

        $this->em->flush();
        $this->restaurantIds[] = $restaurant->getId();

        return $restaurant;
    }

    private function makeIngredient(Restaurant $restaurant, string $name, Allergen $allergen): Ingredient
    {
        $ingredient = new Ingredient();
        $ingredient->setCode('query-count-' . uniqid('', true));
        $ingredient->setRestaurant($restaurant);
        $translation = new IngredientTranslation();
        $translation->setLocale('es');
        $translation->setName($name);
        $ingredient->addTranslation($translation);
        $link = new IngredientAllergen();
        $link->setAllergen($allergen);
        $link->setPresence(AllergenPresence::CONTAINS);
        $ingredient->addAllergenLink($link);
        $this->em->persist($ingredient);
        $this->em->persist($translation);
        $this->em->persist($link);

        return $ingredient;
    }

    private function makeGlobalIngredient(string $name, Allergen $allergen): GlobalIngredient
    {
        $ingredient = new GlobalIngredient();
        $ingredient->setCode('query-count-global-' . uniqid('', true));
        $translation = new GlobalIngredientTranslation();
        $translation->setLocale('es');
        $translation->setName($name);
        $translation->setSource(GlobalIngredientTranslation::SOURCE_DATASET);
        $ingredient->addTranslation($translation);
        $link = new GlobalIngredientAllergen();
        $link->setAllergen($allergen);
        $link->setPresence(AllergenPresence::CONTAINS);
        $ingredient->addAllergenLink($link);
        $this->em->persist($ingredient);
        $this->em->persist($translation);
        $this->em->persist($link);
        $this->em->flush();
        $this->globalIngredientIds[] = $ingredient->getId();

        return $ingredient;
    }

    private function makeOwner(Restaurant $restaurant): int
    {
        $owner = new User();
        $owner->setEmail('query-count-' . uniqid() . '@example.test');
        $owner->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($owner, 'irrelevant-password-1'));
        $owner->setRoles([User::ROLE_OWNER]);
        $owner->setRestaurant($restaurant);
        $this->em->persist($owner);
        $this->em->flush();

        return $owner->getId();
    }

    private function allergen(string $code): ?Allergen
    {
        return $this->em->getRepository(Allergen::class)->findOneBy(['code' => $code]);
    }
}
