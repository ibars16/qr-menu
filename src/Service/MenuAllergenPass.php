<?php

namespace App\Service;

use App\Entity\MenuImportPage;
use App\Service\AI\AIProviderException;
use App\Service\AI\AIProviderFactory;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The second vision call on a menu page, after its extraction: the
 * allergens the menu PRINTS for the dishes read on it
 * (MenuAllergenPromptBuilder), paired with them by PrintedAllergenMatcher
 * and kept inside the page's own extractedData — each matched product gets
 * its "allergens" (MenuImportAssembler saves them), and the raw answer
 * stays under "allergen_pass" for review.
 *
 * An extra: it never makes an import fail. If it fails (Google saturated,
 * a malformed answer, anything), the page simply stays without allergens
 * (addTo()). One retry at most, only after a temporary failure — never the
 * extraction's two, so it doesn't drag the import out. Not counted in the
 * daily import quota (MenuImportQuota counts uploads and pages, and this
 * adds neither).
 */
final class MenuAllergenPass
{
    /** Seconds before the only retry, after a temporary failure (MenuImportExtractionService::isTemporary()). */
    private const RETRY_WAIT = 3;

    public function __construct(
        private readonly AIProviderFactory $providerFactory,
        private readonly MenuAllergenPromptBuilder $promptBuilder,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * For the import: the page (just extracted) gets its printed allergens,
     * or stays as it is if anything goes wrong. The caller flushes.
     */
    public function addTo(MenuImportPage $page, string $imageBytes, string $mimeType): void
    {
        try {
            $page->setExtractedData($this->apply($page->getExtractedData() ?? [], $imageBytes, $mimeType));
        } catch (\Throwable $e) {
            $this->logger->warning('Menu import: printed-allergens pass failed, page kept without allergens', ['pageId' => $page->getId(), 'exception' => $e]);
        }
    }

    /**
     * $pageData (one page's extraction) with the printed allergens added.
     * Unchanged, with no AI call, when the page has no dishes.
     *
     * @throws AIProviderException when no provider answered — for app:menu:eval, which must see it
     */
    public function apply(array $pageData, string $imageBytes, string $mimeType): array
    {
        $names = PrintedAllergenMatcher::dishNames($pageData);
        if ($names === []) {
            return $pageData;
        }

        $answer = $this->ask($imageBytes, $mimeType, $this->promptBuilder->build($names));
        [$pageData] = PrintedAllergenMatcher::merge($pageData, $answer);
        $pageData['allergen_pass'] = $answer;

        return $pageData;
    }

    private function ask(string $imageBytes, string $mimeType, string $instructions): array
    {
        $lastError = null;
        foreach ($this->providerFactory->getAvailableVisionProviders() as $provider) {
            for ($attempt = 1; $attempt <= 2; $attempt++) {
                try {
                    return $provider->analyzeMenuPage($imageBytes, $mimeType, $instructions, 'dishes')->data;
                } catch (AIProviderException $e) {
                    $lastError = $e;
                    if ($attempt === 2 || !MenuImportExtractionService::isTemporary($e)) {
                        break;
                    }
                    $this->clock->sleep(self::RETRY_WAIT);
                }
            }
        }

        throw $lastError ?? new \RuntimeException('No vision-capable AI provider is currently configured.');
    }
}
