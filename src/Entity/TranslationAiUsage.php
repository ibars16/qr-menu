<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * AI calls app:translations:complete made for one restaurant in one month
 * ("2026-12"), against its monthly cap — see TranslationAiUsageCounter, which
 * reads and writes it (plain SQL). Only the background command counts here:
 * the menu's loading screen is never counted nor capped. A new month is a
 * new row, so the count starts again from 0 on its own.
 */
#[ORM\Entity]
#[ORM\Table(name: 'translation_ai_usage')]
class TranslationAiUsage
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Restaurant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Restaurant $restaurant;

    #[ORM\Id]
    #[ORM\Column(length: 7)]
    private string $month;

    #[ORM\Column]
    private int $calls = 0;

    public function __construct(Restaurant $restaurant, string $month)
    {
        $this->restaurant = $restaurant;
        $this->month = $month;
    }

    public function getRestaurant(): Restaurant
    {
        return $this->restaurant;
    }

    public function getMonth(): string
    {
        return $this->month;
    }

    public function getCalls(): int
    {
        return $this->calls;
    }
}
