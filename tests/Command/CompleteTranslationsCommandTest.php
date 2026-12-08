<?php

namespace App\Tests\Command;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Ingredient;
use App\Entity\IngredientTranslation;
use App\Entity\Product;
use App\Entity\ProductIngredient;
use App\Entity\ProductTag;
use App\Entity\ProductTagTranslation;
use App\Entity\ProductTranslation;
use App\Entity\Reseller;
use App\Entity\Restaurant;
use App\Entity\User;
use App\Service\CategoryTranslatorInterface;
use App\Service\ProductTranslatorInterface;
use App\Service\TagTranslatorInterface;
use App\Service\TranslationAiCallMeter;
use App\Service\WarmTranslationLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:translations:complete with fake AIs only (never a real one): finishes
 * what a loading screen left missing, in languages already opened, with the
 * same skips and limits — see CompleteTranslationsCommand.
 *
 * Each restaurant is opened in German (a category and a dish already have
 * their "de" name) and misses, in German: the tagline, a second category, a
 * second dish, a tag and a private ingredient name — 5 AI batches, 10
 * counted calls. Every fake answers "[locale] <text>". Restaurants are on
 * their free trial (never paid) unless a test says otherwise.
 */
final class CompleteTranslationsCommandTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $conn;
    /** @var int[] */
    private array $restaurantIds = [];
    /** @var int[] removed after the restaurants (the foreign key is RESTRICT) */
    private array $resellerIds = [];

    private object $clock;
    private object $dishAi;
    private object $labelAi;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $container = static::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->conn = $container->get(Connection::class);

        $this->clock = new class implements ClockInterface {
            public MockClock $inner;

            public function __construct()
            {
                $this->inner = new MockClock();
            }

            public function now(): \DateTimeImmutable
            {
                return $this->inner->now();
            }

            public function sleep(float|int $seconds): void
            {
                $this->inner->sleep($seconds);
            }

            public function withTimeZone(\DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
        $container->set('clock', $this->clock);

        // Like the real translators, the fakes tell the meter what the AI did:
        // translation + review answered = 2 calls; a failure (network) none;
        // every provider rate limited = none, and the mark.
        $meter = $container->get(TranslationAiCallMeter::class);

        // Dishes, owner texts and ingredient names all go through this one.
        $clock = $this->clock;
        $this->dishAi = new class($clock, $meter) implements ProductTranslatorInterface {
            /** @var list<string> */
            public array $calls = [];
            public bool $fail = false;
            public bool $rateLimited = false;
            /** Seconds the fake clock moves on per call (a slow AI). */
            public int $secondsPerCall = 0;

            public function __construct(private readonly object $clock, private readonly TranslationAiCallMeter $meter) {}

            public function translate(array $products, string $targetLocale, array $sourceLocales = []): array
            {
                $this->calls[] = $targetLocale;
                $this->clock->sleep($this->secondsPerCall);
                if ($this->fail) {
                    throw new \RuntimeException('fake AI down');
                }
                if ($this->rateLimited) {
                    $this->meter->recordRateLimitedEverywhere();

                    return [];
                }
                $this->meter->recordAnswered();
                $this->meter->recordAnswered();

                return array_map(static fn (array $p) => ['name' => "[{$targetLocale}] " . $p['name'], 'description' => null], $products);
            }
        };
        $this->labelAi = new class($meter) implements CategoryTranslatorInterface, TagTranslatorInterface {
            /** @var list<string> */
            public array $calls = [];
            public bool $fail = false;
            public bool $rateLimited = false;

            public function __construct(private readonly TranslationAiCallMeter $meter) {}

            public function translate(array $names, string $targetLocale, array $sourceLocales = []): array
            {
                $this->calls[] = $targetLocale;
                if ($this->fail) {
                    throw new \RuntimeException('fake AI down');
                }
                if ($this->rateLimited) {
                    $this->meter->recordRateLimitedEverywhere();

                    return [];
                }
                $this->meter->recordAnswered();
                $this->meter->recordAnswered();

                return array_map(static fn (string $name) => "[{$targetLocale}] " . $name, $names);
            }
        };
        $container->set(ProductTranslatorInterface::class, $this->dishAi);
        $container->set(CategoryTranslatorInterface::class, $this->labelAi);
        $container->set(TagTranslatorInterface::class, $this->labelAi);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        foreach ($this->restaurantIds as $id) {
            $restaurant = $this->em->find(Restaurant::class, $id);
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
            // owner_text_translation rows go with the restaurant (ON DELETE CASCADE).
            $this->em->remove($restaurant);
            $this->em->flush();
        }
        foreach ($this->resellerIds as $id) {
            $reseller = $this->em->find(Reseller::class, $id);
            if ($reseller) {
                $this->em->remove($reseller);
            }
        }
        $this->em->flush();

        parent::tearDown();
    }

    private function makeRestaurant(): int
    {
        $restaurant = new Restaurant();
        $restaurant->setName('Casa Completar');
        $restaurant->setSlug('complete-tr-test-' . uniqid());
        $restaurant->setPrimaryColor('#000000');
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $restaurant->setTheme('maison');
        $restaurant->setLayout('standard');
        $restaurant->setTagline('Cocina de mar');
        $this->em->persist($restaurant);

        $tag = new ProductTag($restaurant, 'casero-' . uniqid());
        $tagName = new ProductTagTranslation();
        $tagName->setLocale('es');
        $tagName->setName('Casero');
        $tagName->setSource(ProductTagTranslation::SOURCE_HUMAN);
        $tag->addTranslation($tagName);
        $this->em->persist($tagName);
        $this->em->persist($tag);

        $cream = new Ingredient();
        $cream->setCode('test-nata-' . uniqid());
        $cream->setRestaurant($restaurant);
        $creamName = new IngredientTranslation();
        $creamName->setLocale('es');
        $creamName->setName('Nata casera');
        $cream->addTranslation($creamName);
        $this->em->persist($cream);

        // Category 1 + dish 1: already in German (the language is "opened").
        // Category 2 + dish 2: Spanish only.
        foreach ([['Entrantes', 'Vorspeisen', 'Croquetas', 'Kroketten'], ['Postres', null, 'Tarta', null]] as $i => [$catEs, $catDe, $dishEs, $dishDe]) {
            $category = new Category();
            $category->setActive(true);
            $category->setPosition($i);
            $restaurant->addCategory($category);
            $this->em->persist($category);
            foreach (array_filter(['es' => $catEs, 'de' => $catDe]) as $locale => $name) {
                $t = new CategoryTranslation();
                $t->setLocale($locale);
                $t->setName($name);
                $category->addTranslation($t);
                $this->em->persist($t);
            }

            $product = new Product();
            $product->setActive(true);
            $product->setBasePrice(800);
            $category->addProduct($product);
            $this->em->persist($product);
            foreach (array_filter(['es' => $dishEs, 'de' => $dishDe]) as $locale => $name) {
                $t = new ProductTranslation();
                $t->setLocale($locale);
                $t->setName($name);
                $product->addTranslation($t);
                $this->em->persist($t);
            }
            if ($i === 0) {
                $product->addTag($tag);
                $link = new ProductIngredient();
                $link->setIngredient($cream);
                $link->setPosition(0);
                $product->addIngredientLink($link);
                $this->em->persist($link);
            }
        }

        $this->em->flush();
        $id = $restaurant->getId();
        $this->restaurantIds[] = $id;
        $this->em->clear();

        return $id;
    }

    /** @param array<string, mixed> $options */
    private function complete(array $options): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:translations:complete'));
        $tester->execute($options);

        return $tester;
    }

    /** @return array<string, int> what restaurant $id has in $locale, per kind */
    private function counts(int $id, string $locale): array
    {
        $one = fn (string $sql) => (int) $this->conn->fetchOne($sql, [$id, $locale]);

        return [
            'categories'  => $one('SELECT COUNT(*) FROM category_translation ct JOIN category c ON c.id = ct.category_id WHERE c.restaurant_id = ? AND ct.locale = ?'),
            'dishes'      => $one('SELECT COUNT(*) FROM product_translation pt JOIN product p ON p.id = pt.product_id JOIN category c ON c.id = p.category_id WHERE c.restaurant_id = ? AND pt.locale = ?'),
            'tags'        => $one('SELECT COUNT(*) FROM product_tag_translation tt JOIN product_tag t ON t.id = tt.tag_id WHERE t.restaurant_id = ? AND tt.locale = ?'),
            'owner_texts' => $one('SELECT COUNT(*) FROM owner_text_translation WHERE restaurant_id = ? AND locale = ?'),
        ];
    }

    private const NOTHING_NEW = ['categories' => 1, 'dishes' => 1, 'tags' => 0, 'owner_texts' => 0];
    private const COMPLETE    = ['categories' => 2, 'dishes' => 2, 'tags' => 1, 'owner_texts' => 2];

    /** 1 + 3 + 8: fills every gap of the opened language, nothing in a language never opened, nothing in another restaurant. */
    public function testCompletesEveryGapOfAnOpenedLanguageOnly(): void
    {
        $id = $this->makeRestaurant();
        $other = $this->makeRestaurant();
        $versionBefore = $this->em->find(Restaurant::class, $id)->getMenuContentVersion();

        $tester = $this->complete(['--restaurant' => [(string) $id]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("r{$id} de: complete", $tester->getDisplay());
        self::assertSame(self::COMPLETE, $this->counts($id, 'de'));
        $texts = $this->conn->fetchFirstColumn('SELECT translated_text FROM owner_text_translation WHERE restaurant_id = ? AND locale = ? ORDER BY 1', [$id, 'de']);
        self::assertSame(['[de] Cocina de mar', '[de] Nata casera'], $texts, 'tagline and ingredient name');
        self::assertGreaterThan($versionBefore, $this->em->find(Restaurant::class, $id)->getMenuContentVersion(), 'the menu reads it fresh');

        self::assertSame(['categories' => 0, 'dishes' => 0, 'tags' => 0, 'owner_texts' => 0], $this->counts($id, 'fr'), 'never opened in French');
        self::assertSame(self::NOTHING_NEW, $this->counts($other, 'de'), 'another restaurant untouched');
        self::assertNotContains('fr', [...$this->dishAi->calls, ...$this->labelAi->calls]);

        // Nothing left: a second run calls no AI.
        $this->dishAi->calls = $this->labelAi->calls = [];
        $this->complete(['--restaurant' => [(string) $id]]);
        self::assertSame([], [...$this->dishAi->calls, ...$this->labelAi->calls]);
    }

    /** 2: expired, email not confirmed, main-language change in progress → no AI at all. */
    public function testSkipsRestaurantsTheMenuWouldNotTranslateFor(): void
    {
        $expired = $this->makeRestaurant();
        $restaurant = $this->em->find(Restaurant::class, $expired);
        $restaurant->deactivateNow();

        $unconfirmed = $this->makeRestaurant();
        $user = new User();
        $user->setEmail('complete-tr-test-' . uniqid() . '@example.test');
        $user->setPassword('unused-in-tests');
        $user->setRoles([User::ROLE_OWNER]);
        $user->setRestaurant($this->em->find(Restaurant::class, $unconfirmed));
        $user->setEmailConfirmationPending(true);
        $this->em->persist($user);

        $changing = $this->makeRestaurant();
        $this->em->find(Restaurant::class, $changing)->setLanguageChangeTo('fr');
        $this->em->flush();
        $this->em->clear();

        $tester = $this->complete(['--restaurant' => [(string) $expired, (string) $unconfirmed, (string) $changing]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame([], [...$this->dishAi->calls, ...$this->labelAi->calls]);
        foreach ([$expired, $unconfirmed, $changing] as $id) {
            self::assertSame(self::NOTHING_NEW, $this->counts($id, 'de'));
        }
    }

    /** 4: a visit holding the loading screen's lock → skipped without waiting, no AI. */
    public function testSkipsAPairAVisitIsTranslating(): void
    {
        $id = $this->makeRestaurant();
        $visit = DriverManager::getConnection($this->conn->getParams());
        $visit->fetchOne('SELECT pg_advisory_lock(CAST(? AS int4), CAST(? AS int4))', [$id, WarmTranslationLock::localeKey('de')]);

        try {
            $tester = $this->complete(['--restaurant' => [(string) $id]]);
        } finally {
            $visit->close(); // releases the lock
        }

        self::assertStringContainsString("r{$id} de: a visit is translating it, skipped", $tester->getDisplay());
        self::assertSame([], [...$this->dishAi->calls, ...$this->labelAi->calls]);
        self::assertSame(self::NOTHING_NEW, $this->counts($id, 'de'));
    }

    /** 5a: --max-pairs. */
    public function testStopsAtMaxPairs(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();

        $tester = $this->complete(['--restaurant' => [(string) $a, (string) $b], '--max-pairs' => '1']);

        self::assertStringContainsString('Pairs translated: 1', $tester->getDisplay());
        $done = array_values(array_filter([$a, $b], fn (int $id) => $this->counts($id, 'de') === self::COMPLETE));
        self::assertCount(1, $done, 'exactly one of the two');
    }

    /** 5b: --seconds — no new batch nor pair once they've passed. */
    public function testStopsAtTheTimeLimit(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $this->dishAi->secondsPerCall = 200; // the first call alone outlasts --seconds=120

        $tester = $this->complete(['--restaurant' => [(string) $a, (string) $b], '--seconds' => '120']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(1, count($this->dishAi->calls) + count($this->labelAi->calls), 'one AI call, then out of time');
        self::assertStringContainsString('Pairs translated: 1', $tester->getDisplay());
    }

    /** 6: the AI fails → nothing stored, the run ends OK, the next one completes it. */
    public function testAFailedAiIsRetriedOnTheNextRun(): void
    {
        $id = $this->makeRestaurant();
        $this->dishAi->fail = $this->labelAi->fail = true;

        $tester = $this->complete(['--restaurant' => [(string) $id]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString("r{$id} de: still missing some, next run (0 AI calls)", $tester->getDisplay());
        self::assertSame(self::NOTHING_NEW, $this->counts($id, 'de'));
        self::assertSame([], $this->usage($id), 'a failed call (network) is not counted');

        $this->dishAi->fail = $this->labelAi->fail = false;
        $tester = $this->complete(['--restaurant' => [(string) $id]]);

        self::assertStringContainsString("r{$id} de: complete", $tester->getDisplay());
        self::assertSame(self::COMPLETE, $this->counts($id, 'de'));
    }

    private function usage(int $id): array
    {
        return $this->conn->fetchAllKeyValue('SELECT month, calls FROM translation_ai_usage WHERE restaurant_id = ? ORDER BY month', [$id]);
    }

    private function aiCalls(): int
    {
        return count($this->dishAi->calls) + count($this->labelAi->calls);
    }

    /** Cap: a batch that wouldn't fit never starts — 4 calls = 2 batches, never a 3rd. */
    public function testTheMonthlyCapStopsWithoutGoingOver(): void
    {
        $id = $this->makeRestaurant();
        $month = $this->clock->now()->format('Y-m');

        $tester = $this->complete(['--restaurant' => [(string) $id], '--monthly-calls' => '5']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(2, $this->aiCalls(), '2 batches × 2 counted calls = 4 ≤ 5; a 3rd would be 6');
        self::assertSame([$month => 4], $this->usage($id));
        self::assertStringContainsString("r{$id}: monthly translation AI cap reached", $tester->getDisplay());

        // Next run, same month: no AI at all.
        $this->dishAi->calls = $this->labelAi->calls = [];
        $tester = $this->complete(['--restaurant' => [(string) $id], '--monthly-calls' => '5']);
        self::assertSame(0, $this->aiCalls());
        self::assertSame([$month => 4], $this->usage($id));
        self::assertStringContainsString('Pairs translated: 0', $tester->getDisplay());
    }

    /** Cap: a new month starts from 0. */
    public function testTheCapStartsAgainNextMonth(): void
    {
        $id = $this->makeRestaurant();
        $this->clock->inner->modify('2026-12-31 23:50:00');
        $this->conn->executeStatement('INSERT INTO translation_ai_usage (restaurant_id, month, calls) VALUES (?, ?, ?)', [$id, '2026-12', 1500]);

        $this->complete(['--restaurant' => [(string) $id]]);
        self::assertSame(0, $this->aiCalls(), 'December used up');
        self::assertSame(self::NOTHING_NEW, $this->counts($id, 'de'));

        $this->clock->inner->modify('2027-01-01 00:05:00');
        $tester = $this->complete(['--restaurant' => [(string) $id]]);

        self::assertStringContainsString("r{$id} de: complete (10 AI calls)", $tester->getDisplay());
        self::assertSame(self::COMPLETE, $this->counts($id, 'de'));
        self::assertSame(['2026-12' => 1500, '2027-01' => 10], $this->usage($id));
    }

    /** Cap: the loading screen's answered calls count in the same monthly cap. */
    public function testTheLoadingScreenIsCounted(): void
    {
        $id = $this->makeRestaurant();
        $slug = $this->em->find(Restaurant::class, $id)->getSlug();

        $this->client->request('POST', '/r/' . $slug . '/warm-translations?lang=de');

        self::assertResponseIsSuccessful();
        self::assertSame(self::COMPLETE, $this->counts($id, 'de'));
        $answered = 2 * (count($this->dishAi->calls) + count($this->labelAi->calls));
        self::assertGreaterThan(0, $answered);
        self::assertSame([$this->clock->now()->format('Y-m') => $answered], $this->usage($id), 'counted like the cron\'s');
    }

    /** Cap: at the cap the loading screen doesn't call the AI; the menu shows as it is. */
    public function testTheLoadingScreenIsCappedToo(): void
    {
        $id = $this->makeRestaurant();
        $slug = $this->em->find(Restaurant::class, $id)->getSlug();
        $this->conn->executeStatement('INSERT INTO translation_ai_usage (restaurant_id, month, calls) VALUES (?, ?, ?)', [$id, $this->clock->now()->format('Y-m'), 1500]);

        $this->client->request('POST', '/r/' . $slug . '/warm-translations?lang=de');

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->dishAi->calls, 'no AI');
        self::assertSame([], $this->labelAi->calls, 'no AI');
        self::assertSame([$this->clock->now()->format('Y-m') => 1500], $this->usage($id), 'nothing added');
    }

    /** Paying restaurants: every language in advance, but the opened ones first. */
    public function testAPayingRestaurantGetsEveryLanguageOpenedFirst(): void
    {
        $paying = $this->makeRestaurant();
        $restaurant = $this->em->find(Restaurant::class, $paying);
        $restaurant->markPaid('monthly');
        $this->em->flush();
        $this->em->clear();
        $trial = $this->makeRestaurant();

        $tester = $this->complete(['--restaurant' => [(string) $paying], '--max-pairs' => '1']);
        self::assertStringContainsString("r{$paying} de: complete", $tester->getDisplay(), 'the opened language first');

        $tester = $this->complete(['--restaurant' => [(string) $paying, (string) $trial], '--max-pairs' => '50', '--seconds' => '600']);
        self::assertStringContainsString("r{$paying} fr (in advance): complete", $tester->getDisplay());
        $languages = array_keys(require dirname(__DIR__, 2) . '/config/languages.php');
        foreach ($languages as $locale) {
            if ($locale !== 'es') {
                self::assertSame(self::COMPLETE, $this->counts($paying, $locale), "paying: {$locale}");
            }
        }
        self::assertSame(self::COMPLETE, $this->counts($trial, 'de'), 'trial: its opened language');
        self::assertSame(['categories' => 0, 'dishes' => 0, 'tags' => 0, 'owner_texts' => 0], $this->counts($trial, 'fr'), 'trial: nothing in advance');
    }

    /** A restaurant of a reseller (never paid itself, no lastPaidAt): $resellerPays or not. */
    private function makeResellerRestaurant(bool $resellerPays): int
    {
        $reseller = new Reseller('Complete Tr Test Agency');
        $reseller->markPaid(Reseller::PLAN_MONTHLY);
        if (!$resellerPays) {
            $reseller->deactivateNow();
        }
        $this->em->persist($reseller);
        $this->em->flush();
        $this->resellerIds[] = $reseller->getId();

        $id = $this->makeRestaurant();
        $restaurant = $this->em->find(Restaurant::class, $id);
        $restaurant->setReseller($this->em->find(Reseller::class, $reseller->getId()));
        $this->em->flush();
        self::assertNull($restaurant->getLastPaidAt());
        $this->em->clear();

        return $id;
    }

    /** Paying also means a reseller's restaurant whose reseller is up to date, even with no lastPaidAt. */
    public function testAResellerUpToDateGetsEveryLanguageOneNotPayingNothingInAdvance(): void
    {
        $upToDate = $this->makeResellerRestaurant(true);
        $notPaying = $this->makeResellerRestaurant(false);

        $tester = $this->complete(['--restaurant' => [(string) $upToDate, (string) $notPaying], '--max-pairs' => '50', '--seconds' => '600']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        foreach (array_keys(require dirname(__DIR__, 2) . '/config/languages.php') as $locale) {
            if ($locale !== 'es') {
                self::assertSame(self::COMPLETE, $this->counts($upToDate, $locale), "reseller up to date: {$locale}");
                self::assertSame($locale === 'de' ? self::NOTHING_NEW : ['categories' => 0, 'dishes' => 0, 'tags' => 0, 'owner_texts' => 0], $this->counts($notPaying, $locale), "reseller not paying: {$locale}");
            }
        }
        self::assertStringNotContainsString("r{$notPaying} ", $tester->getDisplay());
    }

    /** Every provider rate limited in one batch → the whole run stops, nothing counted; the next run does it. */
    public function testEveryProviderRateLimitedStopsTheRun(): void
    {
        $a = $this->makeRestaurant();
        $b = $this->makeRestaurant();
        $this->dishAi->rateLimited = $this->labelAi->rateLimited = true;

        $tester = $this->complete(['--restaurant' => [(string) $a, (string) $b]]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(1, $this->aiCalls(), 'one batch, then nothing more — not even the other restaurant');
        self::assertStringContainsString('Every AI provider is rate limited: run stopped', $tester->getDisplay());
        self::assertStringContainsString('Pairs translated: 1', $tester->getDisplay());
        self::assertSame([], $this->usage($a), 'a 429 is not counted');
        self::assertSame([], $this->usage($b));

        $this->dishAi->rateLimited = $this->labelAi->rateLimited = false;
        $this->complete(['--restaurant' => [(string) $a, (string) $b]]);

        self::assertSame(self::COMPLETE, $this->counts($a, 'de'));
        self::assertSame(self::COMPLETE, $this->counts($b, 'de'));
        self::assertSame([$this->clock->now()->format('Y-m') => 10], $this->usage($a), 'only the answered calls');
    }
}
