<?php

namespace App\Tests\Support;

use Symfony\Component\Yaml\Yaml;

/**
 * A project dir for AIProviderFactory whose config/ai_providers.yaml is the
 * real one with the providers switched off for production (OpenRouter,
 * OpenAI, Mistral, DeepSeek: not declared in the privacy policy) switched
 * back on — everything else (order, tiers, models, extra_params) exactly as
 * the real file. For tests of adapter behaviour, fallback order and prompts
 * across providers, so they keep covering those providers in case one is
 * declared and re-enabled; production availability is the real file's.
 *
 * Written once per process to var/test-ai-providers (git-ignored var/).
 */
final class AllAiProvidersEnabled
{
    public const IDS = ['openrouter-free', 'openai-mini', 'mistral-large', 'deepseek-chat'];

    private static ?string $dir = null;

    public static function projectDir(): string
    {
        if (self::$dir !== null) {
            return self::$dir;
        }

        $realProjectDir = dirname(__DIR__, 2);
        $data = Yaml::parseFile($realProjectDir . '/config/ai_providers.yaml');

        $found = [];
        foreach ($data['providers'] as $i => $entry) {
            if (in_array($entry['id'], self::IDS, true)) {
                $data['providers'][$i]['enabled'] = true;
                $found[] = $entry['id'];
            }
        }
        if (count($found) !== count(self::IDS)) {
            throw new \LogicException('config/ai_providers.yaml no longer has all of: ' . implode(', ', self::IDS));
        }

        $dir = $realProjectDir . '/var/test-ai-providers';
        if (!is_dir($dir . '/config')) {
            mkdir($dir . '/config', 0755, true);
        }
        file_put_contents($dir . '/config/ai_providers.yaml', Yaml::dump($data, 6, 2));

        return self::$dir = $dir;
    }
}
