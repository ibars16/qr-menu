<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use App\Entity\Restaurant;
use App\Service\CategoryTranslatorInterface;
use App\Service\ProductTranslatorInterface;
use App\Service\TagTranslatorInterface;
use App\Service\TranslationAiCallMeter;
use App\Service\WarmTranslationCooldown;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The loading screen's pause after a failed translation
 * (WarmTranslationCooldown): the AI failing or rate limited for a
 * restaurant + language → no AI from the loading screen for that pair for
 * 10 minutes; other languages, and app:translations:complete, carry on.
 * Fake AI that tells the meter what happened, like the real
 * TranslationAiCaller; fake clock: no real wait.
 */
final class WarmTranslationCooldownTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $conn;
    private MockClock $clock;
    private object $dishAi;
    private object $labelAi;
    private string $slug;
    private ?int $restaurantId = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->conn = $container->get(Connection::class);
        $this->clock = new MockClock('2026-12-08 12:00:00');
        $container->set('clock', $this->clock);

        $meter = $container->get(TranslationAiCallMeter::class);
        $this->dishAi = new class($meter) implements ProductTranslatorInterface {
            /** @var list<string> */
            public array $calls = [];
            /** null = answers; 'failed' = no usable answer; 'rate_limited' = every provider rate limited. */
            public ?string $outcome = null;

            public function __construct(private readonly TranslationAiCallMeter $meter) {}

            public function translate(array $products, string $targetLocale, array $sourceLocales = []): array
            {
                $this->calls[] = $targetLocale;
                if ($this->outcome === 'rate_limited') {
                    $this->meter->recordRateLimitedEverywhere();
                    $this->meter->recordFailed();

                    return [];
                }
                if ($this->outcome === 'failed') {
                    $this->meter->recordFailed();
                    throw new \RuntimeException('fake AI down');
                }
                $this->meter->recordAnswered();

                return array_map(static fn (array $p) => ['name' => "[{$targetLocale}] " . $p['name'], 'description' => null], $products);
            }
        };
        $this->labelAi = new class($meter) implements CategoryTranslatorInterface, TagTranslatorInterface {
            /** @var list<string> */
            public array $calls = [];

            public function __construct(private readonly TranslationAiCallMeter $meter) {}

            public function translate(array $names, string $targetLocale, array $sourceLocales = []): array
            {
                $this->calls[] = $targetLocale;
                $this->meter->recordAnswered();

                return array_map(static fn (string $name) => "[{$targetLocale}] " . $name, $names);
            }
        };
        $container->set(ProductTranslatorInterface::class, $this->dishAi);
        $container->set(CategoryTranslatorInterface::class, $this->labelAi);
        $container->set(TagTranslatorInterface::class, $this->labelAi);

        $this->spanishMenu();
    }

    protected function tearDown(): void
    {
        if ($this->restaurantId !== null) {
            $id = $this->restaurantId;
            $this->conn->executeStatement('DELETE FROM translation_ai_usage WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM product_translation WHERE product_id IN (SELECT p.id FROM product p JOIN category c ON c.id = p.category_id WHERE c.restaurant_id = ?)', [$id]);
            $this->conn->executeStatement('DELETE FROM product WHERE category_id IN (SELECT id FROM category WHERE restaurant_id = ?)', [$id]);
            $this->conn->executeStatement('DELETE FROM category_translation WHERE category_id IN (SELECT id FROM category WHERE restaurant_id = ?)', [$id]);
            $this->conn->executeStatement('DELETE FROM category WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM product_tag_translation WHERE tag_id IN (SELECT id FROM product_tag WHERE restaurant_id = ?)', [$id]);
            $this->conn->executeStatement('DELETE FROM product_tag WHERE restaurant_id = ?', [$id]);
            $this->conn->executeStatement('DELETE FROM restaurant WHERE id = ?', [$id]);
        }

        parent::tearDown();
    }

    /** A Spanish menu: one category, one dish, nothing in French or German yet. */
    private function spanishMenu(): void
    {
        $restaurant = new Restaurant();
        $restaurant->setName('Casa pausa');
        $this->slug = 'warm-cooldown-test-' . uniqid();
        $restaurant->setSlug($this->slug);
        $restaurant->setPrimaryColor('#000000');
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $restaurant->setAdminLocale('es');
        $this->em->persist($restaurant);

        $category = new Category();
        $category->setActive(true);
        $restaurant->addCategory($category);
        $this->em->persist($category);
        $ct = new CategoryTranslation();
        $ct->setLocale('es');
        $ct->setName('Postres');
        $ct->setSource(CategoryTranslation::SOURCE_HUMAN);
        $category->addTranslation($ct);
        $this->em->persist($ct);

        $product = new Product();
        $product->setActive(true);
        $product->setBasePrice(900);
        $product->setPosition(1);
        $category->addProduct($product);
        $this->em->persist($product);
        $pt = new ProductTranslation();
        $pt->setLocale('es');
        $pt->setName('Flan');
        $pt->setSource(ProductTranslation::SOURCE_HUMAN);
        $product->addTranslation($pt);
        $this->em->persist($pt);

        $this->em->flush();
        $this->restaurantId = $restaurant->getId();
        $this->em->clear();
    }

    private function warm(string $locale = 'fr'): void
    {
        $this->client->request('POST', "/r/{$this->slug}/warm-translations?lang={$locale}");
        self::assertResponseIsSuccessful();
        $this->em->clear();
    }

    private function dishTranslated(string $locale): bool
    {
        return (bool) $this->conn->fetchOne(
            'SELECT 1 FROM product_translation pt JOIN product p ON p.id = pt.product_id JOIN category c ON c.id = p.category_id WHERE c.restaurant_id = ? AND pt.locale = ?',
            [$this->restaurantId, $locale],
        );
    }

    public function testAFailurePausesThePairForTenMinutes(): void
    {
        $this->dishAi->outcome = 'failed';
        $this->warm();
        self::assertSame(['fr'], $this->dishAi->calls);
        self::assertFalse($this->dishTranslated('fr'));

        // The AI is back, but it's only been 9 minutes: no AI from the loading screen.
        $this->dishAi->outcome = null;
        $this->clock->modify('+9 minutes');
        $labelCalls = count($this->labelAi->calls);
        $this->warm();
        self::assertSame(['fr'], $this->dishAi->calls, 'not tried again');
        self::assertCount($labelCalls, $this->labelAi->calls, 'no AI at all');
        self::assertFalse($this->dishTranslated('fr'));

        // 10 minutes after the failure: tried again.
        $this->clock->modify('+1 minute');
        $this->warm();
        self::assertSame(['fr', 'fr'], $this->dishAi->calls);
        self::assertTrue($this->dishTranslated('fr'));
    }

    public function testRateLimitedEverywhereAlsoPauses(): void
    {
        $this->dishAi->outcome = 'rate_limited';
        $this->warm();
        self::assertSame(['fr'], $this->dishAi->calls);

        $this->dishAi->outcome = null;
        $this->clock->modify('+5 minutes');
        $this->warm();
        self::assertSame(['fr'], $this->dishAi->calls, 'paused');
        self::assertTrue(static::getContainer()->get(WarmTranslationCooldown::class)->isActive($this->restaurantId, 'fr'));
    }

    public function testOnlyThatLanguageIsPaused(): void
    {
        $this->dishAi->outcome = 'failed';
        $this->warm('fr');

        $this->dishAi->outcome = null;
        $this->warm('de');

        self::assertSame(['fr', 'de'], $this->dishAi->calls);
        self::assertTrue($this->dishTranslated('de'));
    }

    public function testASuccessDoesNotPause(): void
    {
        $this->warm();
        self::assertTrue($this->dishTranslated('fr'));

        self::assertFalse(static::getContainer()->get(WarmTranslationCooldown::class)->isActive($this->restaurantId, 'fr'));
    }

    public function testTheCronIgnoresThePause(): void
    {
        $this->dishAi->outcome = 'failed';
        $this->warm();
        self::assertFalse($this->dishTranslated('fr'));

        $this->dishAi->outcome = null;
        $tester = new CommandTester((new Application(static::$kernel))->find('app:translations:complete'));
        $tester->execute(['--restaurant' => [(string) $this->restaurantId]]);

        self::assertSame(['fr', 'fr'], $this->dishAi->calls, 'the cron tried it');
        self::assertTrue($this->dishTranslated('fr'));
    }
}
