<?php

namespace App\Tests\Controller;

use App\Controller\IngredientsOpenDataController;
use App\Entity\Allergen;
use App\Entity\GlobalIngredient;
use App\Entity\GlobalIngredientAllergen;
use App\Entity\GlobalIngredientTranslation;
use App\Entity\Ingredient;
use App\Entity\IngredientTranslation;
use App\Entity\Restaurant;
use App\Enum\AllergenPresence;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * /datos/ingredientes-odbl.csv (linked from /aviso-legal): the global
 * ingredient library under the ODbL, with the licence on top — and never a
 * restaurant's own ingredients or anything else of a restaurant.
 *
 * Test database only; the day's cached copy is dropped before each test so
 * it reflects the rows made here.
 */
final class IngredientsOpenDataControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $suffix;
    private ?Restaurant $restaurant = null;
    private ?GlobalIngredient $global = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(CacheInterface::class)->delete(IngredientsOpenDataController::CACHE_KEY);
        $this->suffix = uniqid();

        $this->global = new GlobalIngredient();
        $this->global->setCode('odbl-test-' . $this->suffix);
        $translation = new GlobalIngredientTranslation();
        $translation->setLocale('es');
        $translation->setName('Ingrediente global ' . $this->suffix);
        $translation->setSource(GlobalIngredientTranslation::SOURCE_DATASET);
        $this->global->addTranslation($translation);
        $this->em->persist($this->global);
        $this->em->persist($translation);
        $allergen = $this->em->getRepository(Allergen::class)->findOneBy([]);
        if ($allergen) {
            $link = new GlobalIngredientAllergen();
            $link->setAllergen($allergen);
            $link->setPresence(AllergenPresence::CONTAINS);
            $this->global->addAllergenLink($link);
            $this->em->persist($link);
        }

        $this->restaurant = new Restaurant();
        $this->restaurant->setName('Restaurante privado ' . $this->suffix);
        $this->restaurant->setSlug('odbl-restaurant-' . $this->suffix);
        $this->restaurant->setPrimaryColor('#000000');
        $this->restaurant->setCurrency('EUR');
        $this->restaurant->setDefaultLanguage('es');
        $this->em->persist($this->restaurant);
        $own = new Ingredient();
        $own->setCode('own-' . $this->suffix);
        $own->setRestaurant($this->restaurant);
        $ownName = new IngredientTranslation();
        $ownName->setLocale('es');
        $ownName->setName('Salsa secreta ' . $this->suffix);
        $own->addTranslation($ownName);
        $this->em->persist($own);
        $this->em->persist($ownName);

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        if ($this->restaurant) {
            foreach ($this->em->getRepository(Ingredient::class)->findBy(['restaurant' => $this->restaurant->getId()]) as $ingredient) {
                $this->em->remove($ingredient);
            }
            $this->em->flush();
            $restaurant = $this->em->find(Restaurant::class, $this->restaurant->getId());
            if ($restaurant) {
                $this->em->remove($restaurant);
            }
        }
        if ($this->global && ($global = $this->em->find(GlobalIngredient::class, $this->global->getId()))) {
            $this->em->remove($global);
        }
        $this->em->flush();
        static::getContainer()->get(CacheInterface::class)->delete(IngredientsOpenDataController::CACHE_KEY);

        parent::tearDown();
    }

    public function testTheLibraryIsDownloadableWithTheLicence(): void
    {
        $this->client->request('GET', '/datos/ingredientes-odbl.csv');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString(IngredientsOpenDataController::LICENSE_URL, (string) $response->headers->get('Link'));
        self::assertSame('86400', (string) $response->headers->getCacheControlDirective('max-age'));
        self::assertTrue($response->headers->hasCacheControlDirective('public'));

        $csv = (string) $response->getContent();
        $lines = explode("\n", $csv);
        self::assertStringContainsString('Open Database License (ODbL) 1.0', $lines[0]);
        self::assertStringContainsString(IngredientsOpenDataController::LICENSE_URL, $lines[0]);
        self::assertStringContainsString('Open Food Facts contributors', $lines[1]);
        self::assertContains('code,locale,name,name_source,allergens', $lines);

        $row = current(array_filter($lines, fn (string $l) => str_starts_with($l, 'odbl-test-' . $this->suffix . ',')));
        self::assertNotFalse($row, 'the global ingredient is in the file');
        $fields = str_getcsv($row, escape: '');
        self::assertSame(['odbl-test-' . $this->suffix, 'es', 'Ingrediente global ' . $this->suffix, 'dataset'], array_slice($fields, 0, 4));
        $allergen = $this->em->getRepository(Allergen::class)->findOneBy([]);
        if ($allergen) {
            self::assertStringContainsString($allergen->getCode() . ':contains', $fields[4]);
        }
    }

    public function testNoRestaurantDataIsInTheFile(): void
    {
        $this->client->request('GET', '/datos/ingredientes-odbl.csv');

        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Salsa secreta ' . $this->suffix, $csv);
        self::assertStringNotContainsString('own-' . $this->suffix, $csv);
        self::assertStringNotContainsString('Restaurante privado ' . $this->suffix, $csv);
        self::assertStringNotContainsString('odbl-restaurant-' . $this->suffix, $csv);
    }
}
