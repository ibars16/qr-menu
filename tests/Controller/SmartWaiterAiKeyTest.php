<?php

namespace App\Tests\Controller;

use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductTranslation;
use App\Entity\Restaurant;
use App\Entity\SmartWaiterExchangeLog;
use App\Service\AI\AIProviderFactory;
use App\Service\AI\AiKeyScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The public chat (POST /r/{slug}/chat) calls Groq with the restaurant's
 * key: GROQ_FREE_API_KEY on its free trial (Groq's terms don't let it train
 * on API data on either tier, so the trial's chat may use it), GROQ_API_KEY
 * once it pays — SmartWaiterController selects it (AiKeyScope) right after
 * AiAccess lets the chat through.
 *
 * AIProviderFactory is replaced by one on a MockHttpClient that records the
 * key of every Groq request: fake keys, no request reaches a real API.
 * Test database only.
 */
final class SmartWaiterAiKeyTest extends WebTestCase
{
    private const KEYS = [
        'GEMINI_API_KEY' => 'gemini-test-key',
        'GROQ_API_KEY' => 'paid-test-key',
        'GROQ_FREE_API_KEY' => 'free-test-key',
        'OPENAI_API_KEY' => '',
        'OPENROUTER_API_KEY' => '',
        'MISTRAL_API_KEY' => '',
        'DEEPSEEK_API_KEY' => '',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Restaurant $restaurant;

    /** @var array<string, ?string> */
    private array $previousEnv = [];

    /** @var list<string> the key of each Groq request */
    private array $groqKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $name => $value) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
            $_ENV[$name] = $value;
        }

        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $isNeeds = str_contains($options['body'] ?? '', 'avoid');
            $text = $isNeeds ? '{"avoid":[],"diets":[],"allergy":false,"other":false}' : 'Tenemos tortilla.';
            if (parse_url($url, PHP_URL_HOST) === 'api.groq.com') {
                $this->groqKeys[] = preg_replace('/^Authorization: Bearer /i', '', $options['normalized_headers']['authorization'][0] ?? '');

                return new MockResponse(json_encode([
                    'choices' => [['message' => ['content' => $text], 'finish_reason' => 'stop']],
                    'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 5],
                ]));
            }

            return new MockResponse(json_encode([
                'candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => 'STOP']],
            ]));
        });
        $container = static::getContainer();
        $container->set(AIProviderFactory::class, new AIProviderFactory($http, $container->getParameter('kernel.project_dir'), $container->get(AiKeyScope::class)));

        $this->restaurant = new Restaurant(); // on its 7-day free trial
        $this->restaurant->setName('Smart Waiter AI Key Test');
        $this->restaurant->setSlug('sw-ai-key-test-' . uniqid());
        $this->restaurant->setPrimaryColor('#000000');
        $this->restaurant->setCurrency('EUR');
        $this->restaurant->setDefaultLanguage('es');
        $this->em->persist($this->restaurant);

        $category = new Category();
        $category->setActive(true);
        $this->restaurant->addCategory($category);
        $this->em->persist($category);
        $ct = new CategoryTranslation();
        $ct->setLocale('es');
        $ct->setName('Entrantes');
        $category->addTranslation($ct);
        $this->em->persist($ct);

        $product = new Product();
        $product->setBasePrice(900);
        $product->setActive(true);
        $category->addProduct($product);
        $this->em->persist($product);
        $pt = new ProductTranslation();
        $pt->setLocale('es');
        $pt->setName('Tortilla de patatas');
        $product->addTranslation($pt);
        $this->em->persist($pt);

        $this->em->flush();
    }

    protected function tearDown(): void
    {
        $restaurant = $this->em->getRepository(Restaurant::class)->find($this->restaurant->getId());
        if ($restaurant) {
            foreach ($this->em->getRepository(SmartWaiterExchangeLog::class)->findBy(['restaurant' => $restaurant]) as $log) {
                $this->em->remove($log);
            }
            foreach ($this->em->getRepository(Category::class)->findBy(['restaurant' => $restaurant]) as $category) {
                foreach ($this->em->getRepository(Product::class)->findBy(['category' => $category]) as $product) {
                    $this->em->remove($product);
                }
                $this->em->remove($category);
            }
            $this->em->remove($restaurant);
            $this->em->flush();
        }

        foreach ($this->previousEnv as $name => $value) {
            if ($value === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value;
            }
        }

        parent::tearDown();
    }

    public function testTrialRestaurantChatUsesTheFreeGroqKey(): void
    {
        $this->ask();

        self::assertNotEmpty($this->groqKeys, 'the chat tries Groq first (smart_waiter_first)');
        self::assertSame(['free-test-key'], array_values(array_unique($this->groqKeys)));
    }

    public function testPayingRestaurantChatUsesThePaidGroqKey(): void
    {
        $this->restaurant->markPaid('monthly');
        $this->em->flush();

        $this->ask();

        self::assertNotEmpty($this->groqKeys);
        self::assertSame(['paid-test-key'], array_values(array_unique($this->groqKeys)));
    }

    private function ask(): void
    {
        $this->client->request(
            'POST',
            '/r/' . $this->restaurant->getSlug() . '/chat',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['message' => '¿Qué entrantes hay?', 'locale' => 'es']),
        );
        self::assertResponseIsSuccessful();
    }
}
