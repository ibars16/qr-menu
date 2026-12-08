<?php

namespace App\Tests\Service\AI;

use App\Tests\Support\AllAiProvidersEnabled;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The privacy policy only declares Gemini and Groq as AI providers: the
 * others in config/ai_providers.yaml stay switched off in the real file
 * (tests that exercise them use AllAiProvidersEnabled). Re-enabling one
 * means declaring it in privacy/*.html.twig first, then updating this list.
 */
final class UndeclaredProvidersDisabledTest extends TestCase
{
    public function testProvidersNotDeclaredInThePrivacyPolicyAreDisabled(): void
    {
        $data = Yaml::parseFile(dirname(__DIR__, 3) . '/config/ai_providers.yaml');
        $enabled = [];
        foreach ($data['providers'] as $entry) {
            $enabled[$entry['id']] = $entry['enabled'];
        }

        foreach (AllAiProvidersEnabled::IDS as $id) {
            self::assertArrayHasKey($id, $enabled);
            self::assertFalse($enabled[$id], "{$id} must stay disabled until the privacy policy declares it");
        }
    }
}
