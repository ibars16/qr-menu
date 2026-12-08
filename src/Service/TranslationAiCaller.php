<?php

namespace App\Service;

use App\Service\AI\AIModelRouter;
use App\Service\AI\AIFailureReason;
use App\Service\AI\AIProviderAttempt;
use App\Service\AI\AIProviderException;
use App\Service\AI\AIProviderFactory;
use App\Service\AI\AIRequest;
use App\Service\AI\AIResponse;
use App\Service\AI\ChatMessage;
use Psr\Log\LoggerInterface;

/**
 * The AI calls of the dish and label translators (RouterProductTranslator,
 * RouterLabelTranslator), in one place.
 *
 * - complete(): the free groq-llama provider first, then AIModelRouter's
 *   'complex' chain (capable tier, then fast — Gemini) — what a Groq out of
 *   tokens falls back to. Returns the text and which provider wrote it, or
 *   null — also for an answer that didn't end normally
 *   (AIResponse::endedNormally(): cut off at maxTokens or stopped for any
 *   other reason, whichever provider and however it says so): never used,
 *   even when what came back happens to parse, and not sent again
 *   elsewhere (it would most likely be cut off again, and cost twice).
 * - completeElsewhere(): the same request to any available provider BUT the
 *   given one, capable tier first — the review pass when it must be done by
 *   a different AI than the one that translated (the menu's main-language
 *   change, see IndependentReviewTranslator). A failure, or an answer that
 *   didn't end normally (AIResponse::endedNormally(): cut off at maxTokens
 *   or stopped for any other reason), moves on to the next one; none left
 *   = null. It all
 *   waits at most ELSEWHERE_MAX_SECONDS: slower = null (the translation
 *   stays and the conversion goes on).
 */
final class TranslationAiCaller implements TranslationAiCallerInterface
{
    /** The whole review by another AI (every provider tried) waits at most this long; then the translation stays. */
    public const ELSEWHERE_MAX_SECONDS = 10.0;
    /** Not worth starting another provider with less time than this left. */
    private const ELSEWHERE_MIN_SECONDS = 1.0;

    public function __construct(
        private readonly AIModelRouter     $router,
        private readonly AIProviderFactory $providerFactory,
        private readonly LoggerInterface   $logger,
        /** Answered calls, failures and "rate limited everywhere" (see TranslationAiCallMeter). */
        private readonly ?TranslationAiCallMeter $meter = null,
    ) {}

    /**
     * No usable answer — every provider failed or was rate limited, an
     * answer cut off, or an error thrown on the way (a network error) — is
     * marked on the meter as a failure (the loading screen's pause,
     * WarmTranslationCooldown).
     *
     * @return array{content: string, provider: string}|null
     */
    public function complete(string $systemPrompt, string $userContent, int $maxTokens): ?array
    {
        $result = null;
        try {
            return $result = $this->completeOnce($systemPrompt, $userContent, $maxTokens);
        } finally {
            if ($result === null) {
                $this->meter?->recordFailed();
            }
        }
    }

    /** @return array{content: string, provider: string}|null */
    private function completeOnce(string $systemPrompt, string $userContent, int $maxTokens): ?array
    {
        $request = self::request($systemPrompt, $userContent, $maxTokens);

        $freeProvider = $this->providerFactory->getProviderById('groq-llama');
        $freeRateLimited = false;
        if ($freeProvider !== null) {
            try {
                $response = $freeProvider->complete($request);
                $this->meter?->recordAnswered();

                return $this->unlessCutOff($response);
            } catch (AIProviderException $e) {
                $this->meterFailure($e->reason);
                $freeRateLimited = $e->reason === AIFailureReason::RATE_LIMITED;
                $this->logger->warning('groq-llama call failed, falling back to AIModelRouter', [
                    'reason'  => $e->reason->value,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $result = $this->router->route($request, 'complex');
        foreach ($result->attempts as $attempt) {
            $this->meterFailure($attempt->reason);
        }
        if ($result->isSuccess()) {
            $this->meter?->recordAnswered();

            return $this->unlessCutOff($result->response);
        }

        // Every provider tried said "rate limited" (none answered, none failed otherwise).
        $routerRateLimited = $result->attempts !== [] && array_filter(
            $result->attempts,
            static fn (AIProviderAttempt $attempt) => $attempt->reason !== AIFailureReason::RATE_LIMITED,
        ) === [];
        if ($routerRateLimited && ($freeProvider === null || $freeRateLimited)) {
            $this->meter?->recordRateLimitedEverywhere();
        }
        return null;
    }

    /**
     * A failed call that still got an answer — cut off, or with no usable
     * text (HTTP 200 all the same) — is paid, so it counts as answered. A
     * rate limit, HTTP error, timeout or network error doesn't.
     */
    private function meterFailure(AIFailureReason $reason): void
    {
        if (in_array($reason, [AIFailureReason::CUT_OFF, AIFailureReason::INVALID_RESPONSE], true)) {
            $this->meter?->recordAnswered();
        }
    }

    /** @return array{content: string, provider: string}|null null when the answer didn't end normally */
    private function unlessCutOff(AIResponse $response): ?array
    {
        if (!$response->endedNormally()) {
            $this->logger->warning('Translation answer did not end normally (cut off or stopped); not used.', [
                'provider'     => $response->providerId,
                'finishReason' => $response->finishReason,
            ]);

            return null;
        }

        return ['content' => $response->content, 'provider' => $response->providerId];
    }

    public function completeElsewhere(string $systemPrompt, string $userContent, int $maxTokens, string $notProvider): ?string
    {
        $providers = $this->providerFactory->getAvailableProviders();
        $deadline  = microtime(true) + self::ELSEWHERE_MAX_SECONDS;

        foreach ([...$providers['capable'], ...$providers['fast']] as $provider) {
            if ($provider->getId() === $notProvider) {
                continue;
            }
            $left = $deadline - microtime(true);
            if ($left < self::ELSEWHERE_MIN_SECONDS) {
                $this->logger->warning('Independent translation review: out of time; the translation is kept as it is.', [
                    'translatedBy' => $notProvider,
                    'maxSeconds'   => self::ELSEWHERE_MAX_SECONDS,
                ]);

                return null;
            }
            try {
                $response = $provider->complete(self::request($systemPrompt, $userContent, $maxTokens, round($left, 1)));
                $this->meter?->recordAnswered();
            } catch (AIProviderException $e) {
                $this->meterFailure($e->reason);
                $this->logger->warning('Independent translation review: provider failed, trying the next one.', [
                    'provider' => $provider->getId(),
                    'reason'   => $e->reason->value,
                ]);
                continue;
            } catch (\Throwable $e) {
                // max_duration reached surfaces as a transport error, not an AIProviderException.
                $this->logger->warning('Independent translation review: provider failed, trying the next one.', [
                    'provider' => $provider->getId(),
                    'reason'   => microtime(true) >= $deadline - 0.05 ? 'too slow (over ' . self::ELSEWHERE_MAX_SECONDS . ' s)' : 'transport error',
                ]);
                continue;
            }
            if (!$response->endedNormally()) {
                $this->logger->warning('Independent translation review: answer cut off, trying the next one.', [
                    'provider' => $provider->getId(),
                    'reason'   => sprintf('cut off (finish_reason=%s)', $response->finishReason),
                ]);
                continue;
            }

            return $response->content;
        }

        $this->logger->info('Independent translation review: no other provider answered; the translation is kept as it is.', [
            'translatedBy' => $notProvider,
        ]);

        return null;
    }

    /** The request every translation call sends — also PinnedProviderAiCaller's (one place for temperature etc.). */
    public static function request(string $systemPrompt, string $userContent, int $maxTokens, ?float $maxDuration = null): AIRequest
    {
        return new AIRequest(
            systemPrompt: $systemPrompt,
            messages: [new ChatMessage('user', $userContent)],
            maxTokens: $maxTokens,
            temperature: 0.1,
            maxDuration: $maxDuration,
        );
    }
}
