<?php

namespace App\Tests\Service;

use App\Service\AI\AIModelRouter;
use App\Service\AI\AIProviderFactory;
use App\Service\TranslationAiCaller;
use App\Service\TranslationAiCallMeter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What TranslationAiCaller tells the meter, with scripted HTTP answers (no
 * real AI): an answered call (HTTP 200) counts — also cut off or with no
 * usable text, they're paid — a 429, an HTTP error or a network error
 * doesn't; and "rate limited everywhere" only when Groq and the router's
 * whole chain all said 429.
 *
 * Only Groq and Gemini are configured (the two with keys today). The
 * router's 'complex' chain is then Gemini, then Groq again.
 */
final class TranslationAiCallMeterTest extends TestCase
{
    private const KEYS = ['GROQ_API_KEY', 'GEMINI_API_KEY', 'OPENAI_API_KEY', 'MISTRAL_API_KEY', 'DEEPSEEK_API_KEY', 'OPENROUTER_API_KEY'];

    private array $previousEnv = [];
    /** host => list of scripted answers, in order: 'ok', 'cut', 'empty', an HTTP code, or 'network' */
    private array $script = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $env) {
            $this->previousEnv[$env] = $_ENV[$env] ?? null;
            $_ENV[$env] = in_array($env, ['GROQ_API_KEY', 'GEMINI_API_KEY'], true) ? 'test-key-never-sent' : '';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previousEnv as $env => $value) {
            if ($value === null) {
                unset($_ENV[$env]);
            } else {
                $_ENV[$env] = $value;
            }
        }
    }

    /** @return array{0: ?array, 1: TranslationAiCallMeter} */
    private function call(array $groq, array $gemini = [], ?TranslationAiCallMeter $meter = null): array
    {
        $this->script = ['api.groq.com' => $groq, 'generativelanguage.googleapis.com' => $gemini];
        $http = new MockHttpClient(fn (string $method, string $url) => $this->answer((string) parse_url($url, PHP_URL_HOST)));
        $factory = new AIProviderFactory($http, dirname(__DIR__, 2));
        $meter ??= new TranslationAiCallMeter();
        $caller = new TranslationAiCaller(new AIModelRouter($factory, new NullLogger()), $factory, new NullLogger(), $meter);

        return [$caller->complete('Translate.', 'Dishes: []', 512), $meter];
    }

    private function answer(string $host): MockResponse
    {
        $next = array_shift($this->script[$host]) ?? 500;
        if ($next === 'network') {
            return new MockResponse([new \RuntimeException('connection reset')]);
        }
        if (is_int($next)) {
            return new MockResponse('{"error":{"message":"scripted"}}', ['http_code' => $next]);
        }
        $text = $next === 'empty' ? '' : '{"1":"ok"}';
        if ($host === 'generativelanguage.googleapis.com') {
            return new MockResponse(json_encode(['candidates' => [[
                'content'      => ['parts' => [['text' => $text]], 'role' => 'model'],
                'finishReason' => $next === 'cut' ? 'MAX_TOKENS' : 'STOP',
            ]]]));
        }

        return new MockResponse(json_encode(['choices' => [[
            'message'       => ['role' => 'assistant', 'content' => $text],
            'finish_reason' => $next === 'cut' ? 'length' : 'stop',
        ]]]));
    }

    public function testAGroqAnswerCountsOne(): void
    {
        [$result, $meter] = $this->call(['ok']);

        self::assertNotNull($result);
        self::assertSame(1, $meter->answered());
        self::assertFalse($meter->isRateLimitedEverywhere());
        self::assertFalse($meter->hasFailed());
    }

    public function testACutOffAnswerIsNotUsedButCounts(): void
    {
        [$result, $meter] = $this->call(['cut']);

        self::assertNull($result);
        self::assertSame(1, $meter->answered(), 'answered with 200: paid');
        self::assertTrue($meter->hasFailed(), 'no usable answer');
    }

    public function testAnAnswerWithNoUsableTextCounts(): void
    {
        [$result, $meter] = $this->call(['empty'], ['ok']);

        self::assertNotNull($result, 'Gemini answered after');
        self::assertSame(2, $meter->answered(), 'Groq\'s empty 200 + Gemini');
    }

    public function testA429DoesNotCount(): void
    {
        [$result, $meter] = $this->call([429], ['ok']);

        self::assertNotNull($result);
        self::assertSame(1, $meter->answered(), 'only Gemini');
        self::assertFalse($meter->isRateLimitedEverywhere());
        self::assertFalse($meter->hasFailed(), 'Gemini answered');
    }

    public function testEveryProviderRateLimitedIsMarked(): void
    {
        [$result, $meter] = $this->call([429, 429], [429]);

        self::assertNull($result);
        self::assertSame(0, $meter->answered());
        self::assertTrue($meter->isRateLimitedEverywhere());
        self::assertTrue($meter->hasFailed());
    }

    public function testAnHttpErrorIsNeitherCountedNorRateLimited(): void
    {
        [$result, $meter] = $this->call([500, 429], [429]);

        self::assertNull($result);
        self::assertSame(0, $meter->answered());
        self::assertFalse($meter->isRateLimitedEverywhere(), 'Groq failed otherwise, not only 429s');
        self::assertTrue($meter->hasFailed());
    }

    public function testANetworkErrorDoesNotCount(): void
    {
        $meter = new TranslationAiCallMeter();
        try {
            $this->call(['network'], ['network'], $meter);
        } catch (\Throwable) {
            // A transport error may not be an AIProviderException: then it goes
            // up to the translators, which treat the batch as failed.
        }

        self::assertSame(0, $meter->answered());
        self::assertFalse($meter->isRateLimitedEverywhere());
        self::assertTrue($meter->hasFailed(), 'also when the error goes up');
    }
}
