<?php

namespace App\Tests\Service\AI;

use App\Service\AI\AIProviderFactory;
use App\Service\Classification\GeminiClassifierProvider;
use App\Service\GeminiIngredientTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * gemini-flash-lite's model is a fixed version written only in
 * config/ai_providers.yaml: never a "-latest" alias, and the two services
 * that call Gemini on their own use that same model. No real AI call.
 */
final class GeminiPinnedModelTest extends TestCase
{
    private static function factory(MockHttpClient $http): AIProviderFactory
    {
        return new AIProviderFactory($http, dirname(__DIR__, 3));
    }

    public function testGeminiFlashLiteIsAFixedVersionNotAnAlias(): void
    {
        $model = self::factory(new MockHttpClient())->getModel('gemini-flash-lite');

        self::assertSame('gemini-3.5-flash-lite', $model);
        self::assertStringNotContainsString('latest', $model);
    }

    public function testAnUnknownIdIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        self::factory(new MockHttpClient())->getModel('no-such-provider');
    }

    /** @return iterable<string, array{\Closure(MockHttpClient): mixed}> */
    public static function callers(): iterable
    {
        yield 'GeminiIngredientTranslator' => [static fn (MockHttpClient $http) => (new GeminiIngredientTranslator($http, 'k', self::factory($http)))
            ->translate([1 => 'Tomate'], 'it')];
        yield 'GeminiClassifierProvider' => [static fn (MockHttpClient $http) => (new GeminiClassifierProvider($http, 'k', self::factory($http)))
            ->classify([1 => 'Tomate'], 'classify', ['vegan'])];
    }

    #[DataProvider('callers')]
    public function testCallsTheModelFromAiProvidersYaml(\Closure $call): void
    {
        $urls = [];
        $http = new MockHttpClient(function (string $method, string $url) use (&$urls): MockResponse {
            $urls[] = $url;

            return new MockResponse(json_encode(['candidates' => [['content' => ['parts' => [['text' => '{}']]]]]]));
        });

        try {
            $call($http);
        } catch (\Throwable) {
            // Only the outgoing URL matters here.
        }

        self::assertSame(['https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent'], $urls);
    }
}
