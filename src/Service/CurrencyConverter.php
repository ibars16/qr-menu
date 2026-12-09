<?php

namespace App\Service;

use App\Repository\ExchangeRateRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Each EUR → X rate is read once per instance and kept in memory: a menu
 * converts every price (dishes, variants, supplements) with the same one
 * or two rates, and findOneBy() isn't served from Doctrine's identity map,
 * so it used to be a query per price. reset() (ResetInterface, called
 * between requests/messages in long-running processes) drops them, so a
 * rate updated by app:update-exchange-rates is picked up on the next one.
 */
class CurrencyConverter implements ResetInterface
{
    /** @var array<string, ?string> target currency => EUR → target rate (null: no row) */
    private array $rates = [];

    public function __construct(
        private ExchangeRateRepository $repository
    ) {}

    public function reset(): void
    {
        $this->rates = [];
    }

    public function convert(
        int $amountInCents,
        string $fromCurrency,
        string $toCurrency
    ): int
    {
        if ($fromCurrency === $toCurrency) {
            return $amountInCents;
        }

        $fromCurrency = strtoupper($fromCurrency);
        $toCurrency = strtoupper($toCurrency);

        // Rates are stored as EUR → X (ExchangeRateUpdater never stores a
        // EUR → EUR row since the rates API already omits it), so treat EUR
        // itself as an implicit rate of 1.0 rather than requiring a DB row.
        $fromRate = $fromCurrency === 'EUR' ? 1.0 : $this->rateFromEur($fromCurrency);
        $toRate = $toCurrency === 'EUR' ? 1.0 : $this->rateFromEur($toCurrency);

        if ($fromRate === null || $toRate === null) {
            return $amountInCents;
        }

        $amountInEur =
            $amountInCents / (float) $fromRate;

        $converted =
            $amountInEur * (float) $toRate;

        return (int) round($converted);
    }

    private function rateFromEur(string $currency): ?string
    {
        if (!array_key_exists($currency, $this->rates)) {
            $this->rates[$currency] = $this->repository->findOneBy([
                'baseCurrency' => 'EUR',
                'targetCurrency' => $currency,
            ])?->getRate();
        }

        return $this->rates[$currency];
    }
}
