<?php

namespace App\Service;

/**
 * The instructions for the SECOND vision call on a menu page: only the
 * allergens the menu prints for the dishes the first call
 * (MenuVisionPromptBuilder, frozen) already read on that page. A separate
 * prompt on purpose — adding this to the extraction prompt regressed
 * unrelated golden fixtures (see CLAUDE.md).
 *
 * The model gets the page's dish names and must answer with those exact
 * names, so PrintedAllergenMatcher can pair them without guessing. Only
 * what is printed, never deduced; if in doubt, nothing.
 */
final class MenuAllergenPromptBuilder
{
    /**
     * The only allergen codes the model may report: exactly the codes of
     * config/allergens.yaml (the 14 EU allergens, in their order —
     * tests/Service/MenuAllergenPromptBuilderTest keeps the two in step), so
     * MenuImportAssembler can match each one straight to an Allergen.
     */
    public const KNOWN_ALLERGEN_CODES = [
        'gluten', 'crustaceans', 'eggs', 'fish', 'peanuts', 'soybeans', 'milk',
        'nuts', 'celery', 'mustard', 'sesame', 'sulphites', 'lupin', 'molluscs',
    ];

    /** @param list<string> $dishNames the page's dish names, as the extraction read them */
    public function build(array $dishNames): string
    {
        $codes = implode(', ', self::KNOWN_ALLERGEN_CODES);
        $list = implode("\n", array_map(
            static fn (int $i, string $name): string => ($i + 1) . '. ' . $name,
            array_keys($dishNames),
            $dishNames,
        ));

        return <<<PROMPT
            You are reading a photograph of one page of a restaurant's printed menu. Your ONLY job: for the dishes listed below (already transcribed from this same page), report the allergens the menu itself PRINTS for each one. Never invent, guess, or infer anything that isn't actually printed on the page.

            Dishes on this page:
            {$list}

            RULES:
            1. Only report an allergen printed as an allergen of that specific dish: an allergen word printed with the dish (e.g. "Alérgenos: gluten, lácteos", "Contains: milk"), or a number or icon printed with the dish whose meaning is spelled out by an allergen legend printed on this same page.
            2. Never infer an allergen from the dish's name, description, ingredients, or culinary knowledge. "Croquetas de jamón" with no allergen printed for it gets nothing, even though croquetas usually contain gluten and milk.
            3. A number or icon with no legend on this page, a general note for the whole menu (e.g. "ask our staff about allergens"), and a "free from" claim (e.g. "sin gluten", "gluten-free") are never allergens.
            4. Use ONLY these exact codes, never invent a new one: {$codes}. Map the printed word to its code (e.g. "lácteos" → "milk", "frutos de cáscara" → "nuts"). If a printed word doesn't clearly correspond to one of these codes, leave it out.
            5. "presence" is "may_contain" only when the menu prints it as possible traces ("puede contener", "trazas", "may contain"); otherwise "contains".
            6. Copy each dish name EXACTLY as written in the list above. Leave out every dish with no printed allergens. Never add a dish that isn't in the list, and never list the same dish twice. If you can't tell which listed dish an allergen belongs to, leave it out.
            7. Whenever you are not fully confident about an allergen, set its "uncertain" to true. When in doubt, leave it out — an empty "dishes" array is always a valid answer.

            Respond with ONLY a single valid JSON object matching this exact shape — no markdown, no explanation, nothing else:
            {
              "dishes": [
                {
                  "name": "string",
                  "allergens": [{"code": "string", "presence": "contains", "uncertain": false}]
                }
              ]
            }
            PROMPT;
    }
}
