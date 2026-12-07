<?php

namespace App\Tests\Service;

use App\Entity\MenuImportBatch;
use App\Entity\MenuImportPage;
use App\Entity\Restaurant;
use App\Enum\MenuImportPageStatus;
use App\Service\AI\AIProviderException;
use App\Service\AI\AIProviderFactory;
use App\Service\MenuAllergenPass;
use App\Service\MenuAllergenPromptBuilder;
use App\Service\MenuImportExtractionService;
use App\Service\MenuVisionPromptBuilder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The second vision call (printed allergens) inside the real extraction of
 * a page, with a FAKE AI (MockHttpClient: no request ever leaves) and a FAKE
 * clock (MockClock: waits recorded, never slept). Whatever happens to it,
 * the page stays extracted — at worst without allergens.
 */
final class MenuAllergenPassTest extends TestCase
{
    private const OVERLOADED = 'This model is currently experiencing high demand. Spikes in demand are usually temporary. Please try again later.';
    private const GLUTEN = [['code' => 'gluten', 'presence' => 'contains', 'uncertain' => false]];

    private ?string $previousKey = null;
    private string $uploadsDir;
    private MockClock $clock;
    /** @var list<array{url: string, prompt: string}> */
    private array $requests = [];
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $this->previousKey = $_ENV['GEMINI_API_KEY'] ?? null;
        $_ENV['GEMINI_API_KEY'] = 'test-key-never-sent';

        $this->uploadsDir = sys_get_temp_dir() . '/menu-allergen-pass-' . bin2hex(random_bytes(4));
        mkdir($this->uploadsDir . '/menu-imports', 0777, true);
        file_put_contents($this->uploadsDir . '/menu-imports/page.jpg', "\xFF\xD8\xFF\xE0fake-jpeg");

        $this->clock = new MockClock('2026-12-08 12:00:00');
    }

    protected function tearDown(): void
    {
        if ($this->previousKey === null) {
            unset($_ENV['GEMINI_API_KEY']);
        } else {
            $_ENV['GEMINI_API_KEY'] = $this->previousKey;
        }
        @unlink($this->uploadsDir . '/menu-imports/page.jpg');
        @rmdir($this->uploadsDir . '/menu-imports');
        @rmdir($this->uploadsDir);
    }

    public function testThePrintedAllergensAreAddedToTheirDish(): void
    {
        $answer = ['dishes' => [['name' => 'Pan de masa madre', 'allergens' => self::GLUTEN]]];
        $page = $this->analyze([$this->extraction(), $this->answer($answer)]);

        self::assertSame(MenuImportPageStatus::EXTRACTED, $page->getStatus());
        $data = $page->getExtractedData();
        self::assertSame(self::GLUTEN, $data['categories'][0]['products'][0]['allergens']);
        self::assertArrayNotHasKey('allergens', $data['categories'][0]['products'][1]);
        self::assertSame($answer, $data['allergen_pass'], 'the raw answer is kept for review');
        self::assertCount(2, $this->requests);
        self::assertStringContainsString("1. Pan de masa madre\n2. Pimientos de Padrón\n", $this->requests[1]['prompt'], 'asked about this page\'s dishes');
        self::assertSame([], $this->warnings);
    }

    public function testOneRetryAfterHighDemand(): void
    {
        $page = $this->analyze([$this->extraction(), $this->overloaded(), $this->answer(['dishes' => [['name' => 'Pan de masa madre', 'allergens' => self::GLUTEN]]])]);

        self::assertSame(self::GLUTEN, $page->getExtractedData()['categories'][0]['products'][0]['allergens']);
        self::assertCount(3, $this->requests);
        self::assertSame('2026-12-08 12:00:03', $this->clock->now()->format('Y-m-d H:i:s'), 'waited 3 s');
    }

    public function testHighDemandTwiceLeavesThePageExtractedWithoutAllergens(): void
    {
        $page = $this->analyze([$this->extraction(), $this->overloaded(), $this->overloaded(), $this->answer(['dishes' => []])]);

        self::assertSame(MenuImportPageStatus::EXTRACTED, $page->getStatus());
        self::assertNull($page->getErrorMessage());
        self::assertSame($this->extractionData(), $page->getExtractedData(), 'exactly the extraction, nothing added');
        self::assertCount(3, $this->requests, '1 extraction + 2 allergen attempts, never a 3rd');
        self::assertCount(1, $this->warnings);
    }

    public function testAMalformedAnswerIsNotRetriedAndAddsNothing(): void
    {
        $page = $this->analyze([$this->extraction(), $this->answer(['categories' => []]), $this->answer(['dishes' => []])]);

        self::assertSame(MenuImportPageStatus::EXTRACTED, $page->getStatus());
        self::assertSame($this->extractionData(), $page->getExtractedData());
        self::assertCount(2, $this->requests, 'no retry');
        self::assertCount(1, $this->warnings);
    }

    public function testNoAllergensCallWhenTheExtractionFailedOrFoundNoDish(): void
    {
        $failed = $this->analyze([new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => 'not json']]]]]]))]);
        self::assertSame(MenuImportPageStatus::FAILED, $failed->getStatus());
        self::assertCount(1, $this->requests);

        $this->requests = [];
        $empty = $this->analyze([$this->answer(['categories' => []])]);
        self::assertSame(MenuImportPageStatus::EXTRACTED, $empty->getStatus());
        self::assertSame(['categories' => []], $empty->getExtractedData());
        self::assertCount(1, $this->requests);
    }

    public function testApplyLetsTheFailureThroughForTheEvalCommand(): void
    {
        $pass = $this->pass([$this->overloaded(), $this->overloaded()]);

        $this->expectException(AIProviderException::class);
        $pass->apply($this->extractionData(), 'bytes', 'image/jpeg');
    }

    /** @param list<MockResponse> $responses */
    private function pass(array $responses): MenuAllergenPass
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): MockResponse {
            $body = json_decode($options['body'] ?? '{}', true);
            $this->requests[] = ['url' => $url, 'prompt' => $body['systemInstruction']['parts'][0]['text'] ?? ''];

            return array_shift($responses) ?? throw new \LogicException('unexpected extra AI call');
        });
        $logger = new class($this->warnings) extends AbstractLogger {
            public function __construct(private array &$warnings) {}

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->warnings[] = (string) $message;
            }
        };

        return new MenuAllergenPass(new AIProviderFactory($http, dirname(__DIR__, 2)), new MenuAllergenPromptBuilder(), $this->clock, $logger);
    }

    /** @param list<MockResponse> $responses */
    private function analyze(array $responses): MenuImportPage
    {
        $pass = $this->pass($responses);
        $factory = (new \ReflectionProperty(MenuAllergenPass::class, 'providerFactory'))->getValue($pass);

        $service = new MenuImportExtractionService(
            $factory,
            new MenuVisionPromptBuilder(),
            $this->createStub(EntityManagerInterface::class),
            dirname(__DIR__, 2),
            $this->uploadsDir,
            $this->clock,
            $pass,
        );

        $page = new MenuImportPage(new MenuImportBatch(new Restaurant()), 'uploads/menu-imports/page.jpg', 0, 'hash');
        $service->analyzePage($page);

        return $page;
    }

    private function extractionData(): array
    {
        $dish = fn (string $name) => [
            'name' => $name, 'name_uncertain' => false, 'description' => null, 'description_uncertain' => false,
            'price' => 3.5, 'price_uncertain' => false, 'supplement_price' => null, 'recommended' => false,
            'ingredients' => [], 'dietary_markers' => [],
        ];

        return ['detected_language' => 'es', 'categories' => [['name' => 'Para picar', 'products' => [$dish('Pan de masa madre'), $dish('Pimientos de Padrón')]]]];
    }

    private function extraction(): MockResponse
    {
        return $this->answer($this->extractionData());
    }

    private function answer(array $json): MockResponse
    {
        return new MockResponse(json_encode([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($json)]]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5],
        ]));
    }

    private function overloaded(): MockResponse
    {
        return new MockResponse(json_encode(['error' => ['code' => 503, 'message' => self::OVERLOADED, 'status' => 'UNAVAILABLE']]), ['http_code' => 503]);
    }
}
