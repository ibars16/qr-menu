<?php

namespace App\Tests\Controller;

use App\Entity\Allergen;
use App\Entity\Category;
use App\Entity\CategoryTranslation;
use App\Entity\Product;
use App\Entity\ProductAllergenOverride;
use App\Entity\ProductTranslation;
use App\Entity\Restaurant;
use App\Entity\SmartWaiterExchangeLog;
use App\Enum\AllergenPresence;
use App\Service\AI\AIProviderFactory;
use App\Service\SmartWaiterNeedsDetector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The dish cards under a Smart Waiter reply, end to end with a fake AI:
 * the customer avoids gluten, the AI recommends (DISHES line) a gluten-free
 * dish with a photo and a dish with gluten. The reply's dishIds keep the
 * first only, and the menu page has that dish's card with its photo — the
 * chat builds its card from it (_smart_waiter.html.twig, appendDishCards():
 * .dish-card[data-product-id] with a .dish-tpl, photo from .front-img img).
 *
 * Unlike SmartWaiterChatTest, everything is reloaded from the database
 * before each request (em->clear()), as in real life: a menu only ever
 * held in the test's memory hides what the chat actually loads.
 *
 * AIProviderFactory runs on a MockHttpClient, only gemini-flash-lite keyed
 * (fake key): no request reaches a real API. Test database only.
 */
final class SmartWaiterDishCardTest extends WebTestCase
{
    private const KEYS = [
        'GEMINI_API_KEY' => 'test-key-never-sent',
        'GROQ_API_KEY' => '',
        'OPENAI_API_KEY' => '',
        'OPENROUTER_API_KEY' => '',
        'MISTRAL_API_KEY' => '',
        'DEEPSEEK_API_KEY' => '',
    ];
    private const PHOTO = 'sw-card-test-tarta.jpg';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var array<string, mixed> */
    private array $previousEnv = [];
    private string $aiText = '';
    /** What the fake needs detection answers, one per message (default: avoids gluten). */
    private array $detectorAnswers = [];
    private int $restaurantId;
    private string $slug;
    private int $tartaId;
    private int $croquetasId;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $name => $value) {
            $this->previousEnv[$name] = $_ENV[$name] ?? null;
            $_ENV[$name] = $value;
        }

        $this->client = static::createClient();
        $this->client->disableReboot(); // keeps the fake AI below for every request
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ((string) parse_url($url, PHP_URL_HOST) !== 'generativelanguage.googleapis.com') {
                return new MockResponse('{"error":{"message":"unexpected request"}}', ['http_code' => 500]);
            }
            $body = json_decode($options['body'] ?? '{}', true) ?? [];
            // The needs detection: scripted, else this customer avoids gluten.
            $text = str_starts_with($body['systemInstruction']['parts'][0]['text'] ?? '', SmartWaiterNeedsDetector::PROMPT_START)
                ? (array_shift($this->detectorAnswers) ?? '{"avoid":["gluten"],"diets":[],"allergy":true,"other":false}')
                : $this->aiText;

            return new MockResponse(json_encode([
                'candidates' => [['content' => ['parts' => [['text' => $text]], 'role' => 'model'], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 8],
            ]));
        });
        static::getContainer()->set(AIProviderFactory::class, new AIProviderFactory($http, static::getContainer()->getParameter('kernel.project_dir')));

        $restaurant = new Restaurant();
        $restaurant->setName('Smart Waiter Card Test');
        $restaurant->setSlug('sw-card-test-' . uniqid());
        $restaurant->setPrimaryColor('#000000');
        $restaurant->setCurrency('EUR');
        $restaurant->setDefaultLanguage('es');
        $restaurant->setTheme('maison');
        $this->em->persist($restaurant);

        $category = new Category();
        $category->setActive(true);
        $restaurant->addCategory($category);
        $this->em->persist($category);
        $ct = new CategoryTranslation();
        $ct->setLocale('es');
        $ct->setName('Postres y tapas');
        $category->addTranslation($ct);
        $this->em->persist($ct);

        $tarta = $this->dish($category, 'Tarta de queso al horno', AllergenPresence::FREE_FROM, self::PHOTO);
        $croquetas = $this->dish($category, 'Croquetas cremosas de jamón ibérico', AllergenPresence::CONTAINS, null);
        $this->em->flush();

        $this->restaurantId = $restaurant->getId();
        $this->slug = $restaurant->getSlug();
        $this->tartaId = $tarta->getId();
        $this->croquetasId = $croquetas->getId();
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        $restaurant = $this->em->getRepository(Restaurant::class)->find($this->restaurantId);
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

    public function testARecommendedDishWithAPhotoGetsItsCardWithThePhoto(): void
    {
        $this->aiText = sprintf(
            "Sin gluten te recomiendo la tarta de queso al horno.\nDISHES: %d, %d",
            $this->tartaId,
            $this->croquetasId,
        );

        $this->em->clear();
        $this->client->request(
            'POST',
            '/r/' . $this->slug . '/chat',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['message' => '¿Qué me recomiendas sin gluten?', 'locale' => 'es']),
        );
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertFalse($data['error']);
        self::assertSame([$this->tartaId], $data['dishIds'], 'the gluten-free dish gets a card; the one with gluten never does');

        // The card the chat builds for that id: the page's own dish card, with its photo.
        $this->em->clear();
        $crawler = $this->client->request('GET', '/r/' . $this->slug . '?lang=es');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('.dish-card[data-product-id="' . $this->tartaId . '"]');
        self::assertCount(1, $card, 'the recommended dish has a card on the page');
        self::assertCount(1, $card->filter('.dish-tpl'), 'with the detail the chat card opens');
        $photo = $card->filter('.front-img img');
        self::assertCount(1, $photo);
        self::assertStringEndsWith('/uploads/products/' . self::PHOTO, $photo->attr('src'));
    }

    /**
     * "Sin gluten", then clearly "con gluten": the dish with gluten gets its
     * card again, and the staff sentence is gone.
     */
    public function testAfterSayingTheyTakeGlutenTheDishWithGlutenGetsItsCardAgain(): void
    {
        $this->detectorAnswers = [
            '{"avoid":["gluten"],"diets":[],"allergy":true,"other":false}',
            '{"avoid":[],"diets":[],"allergy":false,"other":false,"no_longer_avoid":{"codes":["gluten"],"all_allergies":false,"quote":"con gluten"}}',
        ];
        $this->aiText = sprintf("Te recomiendo las croquetas.\nDISHES: %d", $this->croquetasId);

        $first = $this->chat('¿Qué me recomiendas sin gluten?');
        self::assertSame([], $first['dishIds'], 'while avoiding gluten, never a card for the croquetas');

        $second = $this->chat('¿Qué me recomiendas con gluten?', $first['conversationId']);
        self::assertSame([$this->croquetasId], $second['dishIds']);
        self::assertSame('Te recomiendo las croquetas.', $second['reply'], 'no "nothing confirmed gluten-free" sentence');
    }

    /** @return array<string, mixed> */
    private function chat(string $message, ?string $conversationId = null): array
    {
        $this->em->clear();
        $this->client->request(
            'POST',
            '/r/' . $this->slug . '/chat',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['message' => $message, 'locale' => 'es'] + ($conversationId === null ? [] : ['conversationId' => $conversationId])),
        );
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function dish(Category $category, string $name, AllergenPresence $gluten, ?string $image): Product
    {
        $product = new Product();
        $product->setBasePrice(800);
        $product->setActive(true);
        $product->setImage($image);
        $category->addProduct($product);
        $this->em->persist($product);

        $t = new ProductTranslation();
        $t->setLocale('es');
        $t->setName($name);
        $product->addTranslation($t);
        $this->em->persist($t);

        $override = new ProductAllergenOverride();
        $override->setAllergen($this->em->getRepository(Allergen::class)->findOneBy(['code' => 'gluten']));
        $override->setPresence($gluten);
        $product->addAllergenOverride($override);
        $this->em->persist($override);

        return $product;
    }
}
