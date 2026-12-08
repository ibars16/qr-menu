<?php

namespace App\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * What the translation AI calls (TranslationAiCaller) actually did, for
 * app:translations:complete's monthly cap and its stop on rate limits:
 *
 * - answered(): calls a provider ANSWERED (HTTP 200) — also an answer cut
 *   off or without usable text, since those are paid too. A rate limit
 *   (429), an HTTP error, a timeout or a network error never counts.
 * - isRateLimitedEverywhere(): one call found every provider it tried
 *   (Groq first, then the router's whole chain) rate limited — no point
 *   starting another batch until their quotas come back.
 *
 * Recorded on every translation call, web requests included (harmless:
 * only a TranslationDeadline given this meter, i.e. the command, reads it).
 * The command reset()s it before each restaurant+language pair.
 */
final class TranslationAiCallMeter implements ResetInterface
{
    private int $answered = 0;
    private bool $rateLimitedEverywhere = false;

    public function recordAnswered(): void
    {
        $this->answered++;
    }

    public function recordRateLimitedEverywhere(): void
    {
        $this->rateLimitedEverywhere = true;
    }

    public function answered(): int
    {
        return $this->answered;
    }

    public function isRateLimitedEverywhere(): bool
    {
        return $this->rateLimitedEverywhere;
    }

    public function reset(): void
    {
        $this->answered = 0;
        $this->rateLimitedEverywhere = false;
    }
}
