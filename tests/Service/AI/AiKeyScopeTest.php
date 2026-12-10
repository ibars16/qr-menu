<?php

namespace App\Tests\Service\AI;

use App\Entity\Reseller;
use App\Entity\Restaurant;
use App\Service\AI\AIProviderFactory;
use App\Service\AI\AiKeyScope;
use App\Service\AI\AIRequest;
use App\Service\AI\ChatMessage;
use App\Service\AiAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Paid or free API key (AiAccess::usesPaidKeys(), AiKeyScope,
 * AIProviderFactory): a restaurant on its free trial calls Groq with
 * GROQ_FREE_API_KEY, a paying one — or a reseller's that is up to date —
 * with GROQ_API_KEY; without GROQ_FREE_API_KEY everyone uses GROQ_API_KEY.
 * Gemini has one key for everyone.
 *
 * Real config/ai_providers.yaml through the real factory, against a
 * MockHttpClient that records each request's key: no request reaches a
 * real API, and the keys are fakes.
 */
final class AiKeyScopeTest extends TestCase
{
    private const PAID = 'paid-test-key';
    private const FREE = 'free-test-key';
    private const ENV = ['GROQ_API_KEY', 'GROQ_FREE_API_KEY', 'GEMINI_API_KEY'];

    /** @var array<string, array{env: mixed, server: mixed}> */
    private array $previous = [];

    /** @var list<array{host: string, key: string}> */
    private array $calls = [];

    protected function setUp(): void
    {
        foreach (self::ENV as $name) {
            $this->previous[$name] = ['env' => $_ENV[$name] ?? null, 'server' => $_SERVER[$name] ?? null];
        }
        $this->setEnv('GROQ_API_KEY', self::PAID);
        $this->setEnv('GROQ_FREE_API_KEY', self::FREE);
        $this->setEnv('GEMINI_API_KEY', 'gemini-test-key');
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $values) {
            $this->setEnv($name, $values['env'], $values['server']);
        }
    }

    public function testTrialRestaurantUsesTheFreeGroqKey(): void
    {
        self::assertSame(self::FREE, $this->groqKeyFor(new Restaurant()));
    }

    public function testPayingRestaurantUsesThePaidGroqKey(): void
    {
        $restaurant = new Restaurant();
        $restaurant->markPaid('monthly');

        self::assertSame(self::PAID, $this->groqKeyFor($restaurant));
    }

    public function testRestaurantOfAnUpToDateResellerUsesThePaidKey(): void
    {
        $reseller = new Reseller('Key Scope Agency');
        $reseller->markPaid('monthly');
        $restaurant = new Restaurant();
        $restaurant->setReseller($reseller);
        $restaurant->deactivateNow(); // awaiting its first payment: the reseller preparing the menu

        self::assertSame(self::PAID, $this->groqKeyFor($restaurant));
    }

    public function testRestaurantOfAnExpiredResellerDoesNotUseThePaidKey(): void
    {
        $restaurant = new Restaurant();
        $restaurant->setReseller(new Reseller('Expired Agency')); // paidUntil yesterday

        self::assertFalse(AiAccess::usesPaidKeys($restaurant));
    }

    public function testWithoutTheFreeVariableTheTrialUsesThePaidKey(): void
    {
        $this->setEnv('GROQ_FREE_API_KEY', null);

        self::assertSame(self::PAID, $this->groqKeyFor(new Restaurant()));
    }

    public function testNoRestaurantSelectedUsesThePaidKey(): void
    {
        $scope = new AiKeyScope();
        $this->complete($this->factory($scope), 'groq-llama');

        self::assertSame(self::PAID, $this->calls[0]['key']);
    }

    public function testResetGoesBackToThePaidKey(): void
    {
        $scope = new AiKeyScope();
        $scope->selectFor(new Restaurant());
        $scope->reset();
        $this->complete($this->factory($scope), 'groq-llama');

        self::assertSame(self::PAID, $this->calls[0]['key']);
    }

    public function testGeminiHasOneKeyForEveryone(): void
    {
        $scope = new AiKeyScope();
        $scope->selectFor(new Restaurant());
        $this->complete($this->factory($scope), 'gemini-flash-lite');

        self::assertSame('gemini-test-key', $this->calls[0]['key']);
    }

    private function groqKeyFor(Restaurant $restaurant): string
    {
        $scope = new AiKeyScope();
        $scope->selectFor($restaurant);
        $this->complete($this->factory($scope), 'groq-llama');
        self::assertCount(1, $this->calls);
        self::assertSame('api.groq.com', $this->calls[0]['host']);

        return $this->calls[0]['key'];
    }

    private function factory(AiKeyScope $scope): AIProviderFactory
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = $options['normalized_headers'] ?? [];
            $key = isset($headers['authorization'][0])
                ? preg_replace('/^Authorization: Bearer /i', '', $headers['authorization'][0])
                : substr($headers['x-goog-api-key'][0] ?? '', strlen('x-goog-api-key: '));
            $this->calls[] = ['host' => (string) parse_url($url, PHP_URL_HOST), 'key' => $key];

            return str_contains($url, 'generativelanguage')
                ? new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']]]))
                : new MockResponse(json_encode(['choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']]]));
        });

        return new AIProviderFactory($http, dirname(__DIR__, 3), $scope);
    }

    private function complete(AIProviderFactory $factory, string $providerId): void
    {
        $provider = $factory->getProviderById($providerId);
        self::assertNotNull($provider, "{$providerId} must be configured");
        $provider->complete(new AIRequest('system', [new ChatMessage('user', 'hola')]));
    }

    private function setEnv(string $name, mixed $env, mixed $server = 'same'): void
    {
        $server = $server === 'same' ? $env : $server;
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
    }
}
