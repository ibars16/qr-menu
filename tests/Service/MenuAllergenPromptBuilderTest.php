<?php

namespace App\Tests\Service;

use App\Service\MenuAllergenPromptBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Not the prompt's behaviour (that's tests/VisionEval, with the real model):
 * only that it offers exactly the app's allergen codes and asks about the
 * page's own dish names, nothing more.
 */
final class MenuAllergenPromptBuilderTest extends TestCase
{
    public function testAllergenCodesAreExactlyThoseOfConfigAllergensYaml(): void
    {
        $yaml = Yaml::parseFile(dirname(__DIR__, 2) . '/config/allergens.yaml');

        self::assertSame(array_column($yaml['allergens'], 'code'), MenuAllergenPromptBuilder::KNOWN_ALLERGEN_CODES);
    }

    public function testThePromptListsThePageDishesAndTheCodes(): void
    {
        $prompt = (new MenuAllergenPromptBuilder())->build(['Pan de masa madre', 'Croquetas cremosas de jamón ibérico (6 uds.)']);

        self::assertStringContainsString("1. Pan de masa madre\n2. Croquetas cremosas de jamón ibérico (6 uds.)\n", $prompt);
        self::assertStringContainsString(implode(', ', MenuAllergenPromptBuilder::KNOWN_ALLERGEN_CODES), $prompt);
        self::assertStringContainsString('"dishes": [', $prompt);
        self::assertStringContainsString('Never infer an allergen', $prompt);
    }
}
