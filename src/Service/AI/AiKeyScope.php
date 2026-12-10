<?php

namespace App\Service\AI;

use App\Entity\Restaurant;
use App\Service\AiAccess;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which API key the AI calls about to be made use: the paid one or the free
 * one, for the providers config/ai_providers.yaml gives a free_api_key_env
 * (today only Groq; Gemini has a single key, paid in production).
 *
 * Every entry point that runs AI work for a restaurant calls selectFor()
 * right after AiAccess lets it through — AiAccessGate (the /admin actions
 * marked #[RequiresAi]), the public chat and warm-translations, the
 * main-language change from Configuración, the background menu import —
 * and app:translations:complete before each restaurant+language pair.
 * AIProviderFactory reads it when it builds a provider.
 *
 * Not selected (a console tool, the global ingredient library, anything
 * with no restaurant behind it): the paid key. reset() between requests
 * (ResetInterface) puts it back there.
 */
final class AiKeyScope implements ResetInterface
{
    private bool $free = false;

    public function selectFor(Restaurant $restaurant): void
    {
        $this->free = !AiAccess::usesPaidKeys($restaurant);
    }

    /** True while the free keys are selected (a restaurant on its trial). */
    public function usesFreeKeys(): bool
    {
        return $this->free;
    }

    public function reset(): void
    {
        $this->free = false;
    }
}
