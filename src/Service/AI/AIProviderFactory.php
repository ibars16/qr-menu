<?php

namespace App\Service\AI;

use App\Service\AI\Adapter\GeminiAdapter;
use App\Service\AI\Adapter\GeminiVisionAdapter;
use App\Service\AI\Adapter\OpenAICompatibleAdapter;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds AIProviderInterface instances from config/ai_providers.yaml —
 * the single source of truth for which providers exist, in what order, and
 * which env var holds each one's key. A provider whose key isn't actually
 * set (empty, or the literal Gemini placeholder already committed to .env)
 * is simply left out rather than being handed to the router to fail on
 * every request.
 *
 * An entry may also name a free_api_key_env: the key used instead while
 * AiKeyScope says the restaurant is on its free trial (see apiKey()).
 *
 * Same "config file read at runtime by a plain service" shape as
 * DefaultTagSeeder / config/preset_tags.yaml.
 */
final class AIProviderFactory
{
    private const PLACEHOLDER_VALUES = ['your-gemini-api-key-here'];

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $providersByTier = null;

    /** @var list<string>|null */
    private ?array $smartWaiterFirst = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly string $projectDir,
        /** Paid or free key (free_api_key_env); null = always the paid one. */
        private readonly ?AiKeyScope $keyScope = null,
    ) {}

    /**
     * Every enabled, key-configured provider by tier — what AIModelRouter
     * (Smart Waiter) and TranslationAiCaller try in order. Never includes a
     * manual_only entry (see config/ai_providers.yaml).
     *
     * @return array{fast: AIProviderInterface[], capable: AIProviderInterface[]}
     */
    public function getAvailableProviders(): array
    {
        $byTier = ['fast' => [], 'capable' => []];

        foreach ($this->loadConfig() as $tier => $entries) {
            foreach ($entries as $entry) {
                if (!$entry['enabled'] || self::isManualOnly($entry)) {
                    continue;
                }
                $apiKey = $this->apiKey($entry);
                if ($apiKey === null) {
                    continue; // not configured — silently unavailable, not a failure
                }

                $byTier[$tier][] = $this->build($entry, $apiKey);
            }
        }

        return $byTier;
    }

    /**
     * Same availability logic as getAvailableProviders() — enabled, key
     * actually configured — filtered to entries marked supports_vision,
     * ordered by priority within tier exactly like the chat list (tier
     * itself is irrelevant here; menu-import extraction doesn't route by
     * complexity, there's just one ordered list to try).
     *
     * @return MenuVisionAnalyzer[]
     */
    public function getAvailableVisionProviders(): array
    {
        $providers = [];

        foreach ($this->loadConfig() as $entries) {
            foreach ($entries as $entry) {
                if (!$entry['enabled'] || self::isManualOnly($entry) || !($entry['supports_vision'] ?? false)) {
                    continue;
                }
                $apiKey = $this->apiKey($entry);
                if ($apiKey === null) {
                    continue;
                }

                $providers[] = $this->buildVision($entry, $apiKey);
            }
        }

        // loadConfig() already sorts each tier's entries by priority, and
        // this loop walks tiers in a fixed order — sufficient ordering for
        // today's single vision provider. Revisit if a second one is ever
        // added to a different tier than "fast".
        return $providers;
    }

    /**
     * config/ai_providers.yaml's smart_waiter_first: the provider ids Smart
     * Waiter tries first, in order (AIModelRouter::route()'s $tryFirst).
     * Only Smart Waiter asks for it — translations, language detection and
     * menu photos keep the tier order. Ids as written; the router skips any
     * that isn't available.
     *
     * @return list<string>
     */
    public function getSmartWaiterFirst(): array
    {
        if ($this->smartWaiterFirst === null) {
            $this->loadConfig();
        }

        return $this->smartWaiterFirst;
    }

    /**
     * USD per 1M tokens for the given provider, as configured in
     * config/ai_providers.yaml — null for either side (or both) whenever
     * that provider hasn't declared pricing, e.g. every free-tier entry
     * today. Used only to compute an estimated cost for analytics; a null
     * here means SmartWaiterExchangeLog stores null rather than a guess.
     *
     * @return array{input: ?float, output: ?float}|null null if the provider id is unknown
     */
    public function getPricing(string $providerId): ?array
    {
        foreach ($this->loadConfig() as $entries) {
            foreach ($entries as $entry) {
                if ($entry['id'] === $providerId) {
                    return [
                        'input' => $entry['cost_per_1m_input'] ?? null,
                        'output' => $entry['cost_per_1m_output'] ?? null,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Looks up one configured provider by its `id` (config/ai_providers.yaml),
     * ignoring tier — for a caller that wants a *specific* provider tried
     * first on its own terms (e.g. RouterProductTranslator preferring the
     * free groq-llama entry for translation specifically) without touching
     * that provider's tier/priority, which stays exactly as-is for
     * AIModelRouter's normal callers (Smart Waiter). Same
     * enabled+key-configured availability check as getAvailableProviders().
     * Returns null if the id doesn't exist, is disabled, or has no key set.
     * The only way to reach a manual_only entry: only manual console tools
     * ask for one by its id (app:smart-waiter:ask --modelos).
     */
    public function getProviderById(string $id): ?AIProviderInterface
    {
        foreach ($this->loadConfig() as $entries) {
            foreach ($entries as $entry) {
                if ($entry['id'] !== $id) {
                    continue;
                }
                if (!$entry['enabled']) {
                    return null;
                }
                $apiKey = $this->apiKey($entry);
                if ($apiKey === null) {
                    return null;
                }

                return $this->build($entry, $apiKey);
            }
        }

        return null;
    }

    /**
     * The `model` config/ai_providers.yaml gives the provider with this id,
     * whether or not it is enabled or has a key — for a service that calls
     * that model on its own (GeminiIngredientTranslator,
     * GeminiClassifierProvider), so the model is written in one place only.
     *
     * @throws \RuntimeException if no provider has that id
     */
    public function getModel(string $id): string
    {
        foreach ($this->loadConfig() as $entries) {
            foreach ($entries as $entry) {
                if ($entry['id'] === $id) {
                    return $entry['model'];
                }
            }
        }

        throw new \RuntimeException(sprintf('No provider "%s" in config/ai_providers.yaml', $id));
    }

    /** manual_only: true — only manual console tools may use it, asking by its id; never the chat, translations or menu photos. */
    private static function isManualOnly(array $entry): bool
    {
        return ($entry['manual_only'] ?? false) === true;
    }

    private function build(array $entry, string $apiKey): AIProviderInterface
    {
        return match ($entry['adapter']) {
            'gemini' => new GeminiAdapter($this->httpClient, $entry['id'], $entry['model'], $apiKey),
            'openai_compatible' => new OpenAICompatibleAdapter($this->httpClient, $entry['id'], $entry['model'], $entry['base_url'], $apiKey, $entry['extra_params'] ?? []),
            default => throw new \RuntimeException(sprintf('Unknown AI provider adapter "%s" for provider "%s"', $entry['adapter'], $entry['id'])),
        };
    }

    private function buildVision(array $entry, string $apiKey): MenuVisionAnalyzer
    {
        return match ($entry['adapter']) {
            'gemini' => new GeminiVisionAdapter($this->httpClient, $entry['id'], $entry['model'], $apiKey),
            default => throw new \RuntimeException(sprintf('Adapter "%s" (provider "%s") has supports_vision: true but no vision implementation exists for it yet', $entry['adapter'], $entry['id'])),
        };
    }

    /** @return array{fast: list<array<string, mixed>>, capable: list<array<string, mixed>>} */
    private function loadConfig(): array
    {
        if ($this->providersByTier !== null) {
            return $this->providersByTier;
        }

        $data = Yaml::parseFile($this->projectDir . '/config/ai_providers.yaml');
        $this->smartWaiterFirst = array_values(array_filter($data['smart_waiter_first'] ?? [], 'is_string'));

        $byTier = ['fast' => [], 'capable' => []];
        foreach ($data['providers'] as $entry) {
            $byTier[$entry['tier']][] = $entry;
        }

        foreach ($byTier as $tier => $entries) {
            usort($entries, static fn (array $a, array $b) => $a['priority'] <=> $b['priority']);
            $byTier[$tier] = $entries;
        }

        return $this->providersByTier = $byTier;
    }

    /**
     * The key this entry's calls use now, or null when it has none set
     * (empty or a placeholder). While AiKeyScope selects the free keys (a
     * restaurant on its trial), an entry with a free_api_key_env uses that
     * key — unless it isn't set: then its api_key_env, so without the free
     * variable nothing changes.
     */
    private function apiKey(array $entry): ?string
    {
        if ($this->keyScope?->usesFreeKeys() && isset($entry['free_api_key_env'])) {
            $free = $this->configuredKey($entry['free_api_key_env']);
            if ($free !== null) {
                return $free;
            }
        }

        return $this->configuredKey($entry['api_key_env']);
    }

    private function configuredKey(string $envName): ?string
    {
        $value = $this->resolveEnv($envName);

        return $value === null || $value === '' || in_array($value, self::PLACEHOLDER_VALUES, true) ? null : $value;
    }

    private function resolveEnv(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? trim($value) : null;
    }
}
