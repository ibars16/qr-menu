<?php

namespace App\Service\AI;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Tries providers in tier order for the given complexity, catching
 * AIProviderException and moving to the next one — a failed, unavailable,
 * quota-exhausted, or rate-limited provider never surfaces to the customer
 * as anything other than a slightly later answer from someone else. Always
 * falls through to the *other* tier too, rather than giving up when a whole
 * tier is down: a fast-tier answer to a complex question beats no answer.
 *
 * Only returns null (via AIRouterResult::isSuccess() === false) when every
 * configured, available provider across both tiers has failed — the caller
 * is responsible for the one honest thing to say at that point, never for
 * inventing an answer.
 */
final class AIModelRouter
{
    /** With $until: not worth starting another provider with less time than this left. */
    public const MIN_SECONDS_PER_PROVIDER = 1.0;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly AIProviderFactory $providerFactory,
        private readonly LoggerInterface $logger,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new NativeClock();
    }

    /**
     * $rejectCutOff: an answer that didn't end normally
     * (AIResponse::endedNormally() — cut off at max tokens, or stopped for
     * any other reason, whichever provider and however it says so) counts
     * as that provider failing (AIFailureReason::CUT_OFF, logged with its
     * finish reason) and the next one is tried. Off by default: the
     * translation callers deliberately receive the cut-off answer and
     * decide for themselves (see TranslationAiCaller). Smart Waiter turns
     * it on — a customer must never see a half answer.
     *
     * $tryFirst: provider ids tried before everyone else, in this order,
     * whatever the complexity — then the rest in the usual tier order, none
     * twice. An id that isn't available is skipped. Empty by default: only
     * Smart Waiter passes it (AIProviderFactory::getSmartWaiterFirst()), so
     * the translation callers' order never changes.
     *
     * $accept: when given, an answer it returns false for counts as that
     * provider failing (AIFailureReason::INVALID_RESPONSE) and the next one
     * is tried — e.g. SmartWaiterNeedsDetector's JSON that doesn't validate.
     *
     * $until: the whole chain ends by then (Smart Waiter's total limit,
     * SmartWaiterService::MAX_SECONDS). Each provider may take only the
     * time left (AIRequest::$maxDuration); with less than
     * MIN_SECONDS_PER_PROVIDER left no other one starts — the chain stops
     * there, as failed (AIFailureReason::TIMEOUT). A request cut off by
     * that limit (a transport error, not an AIProviderException) is that
     * provider failing too. Null by default: no total limit.
     *
     * @param list<string>                     $tryFirst
     * @param (\Closure(AIResponse): bool)|null $accept
     */
    public function route(AIRequest $request, string $complexity, bool $rejectCutOff = false, array $tryFirst = [], ?\Closure $accept = null, ?\DateTimeImmutable $until = null): AIRouterResult
    {
        $providers = $this->providerFactory->getAvailableProviders();
        $primary = $complexity === 'complex' ? $providers['capable'] : $providers['fast'];
        $secondary = $complexity === 'complex' ? $providers['fast'] : $providers['capable'];

        $attempts = [];
        foreach (self::order([...$primary, ...$secondary], $tryFirst) as $provider) {
            $providerRequest = $request;
            if ($until !== null) {
                $left = $this->secondsLeft($until);
                if ($left < self::MIN_SECONDS_PER_PROVIDER) {
                    $attempts[] = new AIProviderAttempt($provider->getId(), AIFailureReason::TIMEOUT, 'out of time: the whole chain\'s limit was reached before ' . $provider->getId());
                    $this->logger->warning('AI chain out of time, no more providers tried', ['next' => $provider->getId()]);
                    break;
                }
                $providerRequest = self::withMaxDuration($request, $left);
            }
            try {
                $response = $provider->complete($providerRequest);
                if ($rejectCutOff && !$response->endedNormally()) {
                    $attempts[] = new AIProviderAttempt(
                        $response->providerId,
                        AIFailureReason::CUT_OFF,
                        sprintf('%s answer did not end normally (finish_reason=%s)', $response->providerId, $response->finishReason),
                    );
                    $this->logger->warning('AI answer did not end normally, trying next', [
                        'provider' => $response->providerId,
                        'finishReason' => $response->finishReason,
                    ]);
                    continue;
                }
                if ($accept !== null && !$accept($response)) {
                    $attempts[] = new AIProviderAttempt(
                        $response->providerId,
                        AIFailureReason::INVALID_RESPONSE,
                        sprintf('%s answer was not accepted by the caller', $response->providerId),
                    );
                    $this->logger->warning('AI answer not accepted, trying next', ['provider' => $response->providerId]);
                    continue;
                }

                return new AIRouterResult($response, $attempts);
            } catch (AIProviderException $e) {
                $attempts[] = new AIProviderAttempt($e->providerId, $e->reason, $e->getMessage());
                $this->logger->warning('AI provider failed, trying next', [
                    'provider' => $e->providerId,
                    'reason' => $e->reason->value,
                    'message' => $e->getMessage(),
                ]);
            } catch (TransportExceptionInterface $e) {
                // Only with $until: its max_duration surfaces as a transport error.
                if ($until === null) {
                    throw $e;
                }
                $reason = $this->secondsLeft($until) < self::MIN_SECONDS_PER_PROVIDER ? AIFailureReason::TIMEOUT : AIFailureReason::NETWORK_ERROR;
                $attempts[] = new AIProviderAttempt($provider->getId(), $reason, $provider->getId() . ' transport error: ' . $e->getMessage());
                $this->logger->warning('AI provider failed, trying next', [
                    'provider' => $provider->getId(),
                    'reason' => $reason->value,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        if (empty($attempts) && empty($primary) && empty($secondary)) {
            $this->logger->error('No AI providers are configured at all — every api_key_env is empty or a placeholder.');
        }

        return new AIRouterResult(null, $attempts);
    }

    private function secondsLeft(\DateTimeImmutable $until): float
    {
        return ((float) $until->format('U.u')) - ((float) $this->clock->now()->format('U.u'));
    }

    /** $request, taking at most $seconds (or less, if it already had a shorter limit). */
    private static function withMaxDuration(AIRequest $request, float $seconds): AIRequest
    {
        $seconds = round($seconds, 1);
        if ($request->maxDuration !== null && $request->maxDuration <= $seconds) {
            return $request;
        }

        return new AIRequest(
            systemPrompt: $request->systemPrompt,
            messages: $request->messages,
            maxTokens: $request->maxTokens,
            temperature: $request->temperature,
            maxDuration: $seconds,
            timeout: $request->timeout,
        );
    }

    /**
     * @param AIProviderInterface[] $providers in tier order
     * @param list<string>          $tryFirst
     *
     * @return AIProviderInterface[] the $tryFirst ones that are there, in that order, then the rest as they were
     */
    private static function order(array $providers, array $tryFirst): array
    {
        $first = [];
        foreach ($tryFirst as $id) {
            foreach ($providers as $i => $provider) {
                if ($provider->getId() === $id) {
                    $first[] = $provider;
                    unset($providers[$i]);
                    break;
                }
            }
        }

        return [...$first, ...array_values($providers)];
    }
}
