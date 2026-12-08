<?php

namespace App\Service;

use Psr\Clock\ClockInterface;

/**
 * Until when the loading screen's translation (MenuController::
 * warmTranslations()) may START a new AI batch. The screen itself waits
 * 25 s (menu/loading.html.twig) and then shows the menu anyway; a batch
 * started later would only finish after the customer has left. Whatever
 * isn't done by then is still missing, so the next visit's loading screen
 * does it — never what was already stored.
 *
 * Read through the clock (symfony/clock), so a test can move time on with
 * a MockClock instead of waiting.
 *
 * Optionally also a call budget (withCallBudget(), app:translations:complete
 * only — the loading screen has none): startBatch() then refuses a batch
 * whose CALLS_PER_BATCH answered calls could go over it, so the budget is
 * never exceeded, and any batch once every provider is rate limited.
 * Only answered calls count (TranslationAiCallMeter): a 429 is free.
 */
final class TranslationDeadline
{
    /** No new batch after this many seconds of the loading screen's request. */
    public const WARM_SECONDS = 20.0;

    private function __construct(
        private readonly ClockInterface     $clock,
        private readonly \DateTimeImmutable $at,
    ) {}

    public static function in(ClockInterface $clock, float $seconds): self
    {
        return new self($clock, $clock->now()->modify(sprintf('+%d milliseconds', (int) round($seconds * 1000))));
    }

    public function isPassed(): bool
    {
        return $this->clock->now() >= $this->at;
    }

    /**
     * The most AI calls one translation batch can be answered: the
     * translation and its review pass. A batch only starts if that many
     * more still fit in the budget, so the budget is never exceeded.
     */
    public const CALLS_PER_BATCH = 2;

    private ?int $callBudget = null;
    private ?TranslationAiCallMeter $meter = null;

    /**
     * The same deadline (same clock and time), with at most $calls ANSWERED
     * AI calls, as $meter counts them (reset it first), and no new batch
     * once $meter saw every provider rate limited.
     */
    public function withCallBudget(int $calls, TranslationAiCallMeter $meter): self
    {
        $copy = new self($this->clock, $this->at);
        $copy->callBudget = max(0, $calls);
        $copy->meter = $meter;

        return $copy;
    }

    /**
     * Asked right before each AI batch: true = start it, false = don't —
     * out of time, out of call budget, or every provider rate limited.
     * Without a budget it's exactly !isPassed().
     */
    public function startBatch(): bool
    {
        return !$this->isPassed() && !$this->isOutOfCalls() && !$this->isRateLimitedEverywhere();
    }

    /** True when a call budget is set and can't cover one more batch. */
    public function isOutOfCalls(): bool
    {
        return $this->callBudget !== null && $this->callsUsed() + self::CALLS_PER_BATCH > $this->callBudget;
    }

    /** True when a call budget is set and its meter saw every provider rate limited. */
    public function isRateLimitedEverywhere(): bool
    {
        return $this->meter?->isRateLimitedEverywhere() ?? false;
    }

    /** Answered AI calls since the budget was set (0 without one). */
    public function callsUsed(): int
    {
        return $this->meter?->answered() ?? 0;
    }
}
