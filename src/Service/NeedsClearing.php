<?php

namespace App\Service;

/**
 * What a Smart Waiter customer clearly said they CAN have after all — the
 * one way a restriction leaves a conversation
 * (SmartWaiterConversationStore::applyDetection() → CustomerNeeds::without()).
 * Built only by SmartWaiterNeedsDetector::clearing(), which gives none()
 * at the slightest doubt: a wrong "I can have it now" is dangerous, a
 * wrong "still avoiding it" is not.
 *
 * - codes:        allergen codes (CustomerNeeds::ALLERGENS) no longer avoided;
 * - allAllergies: "I have no allergies or intolerances" — every allergen
 *                 and "other" go, diets stay.
 */
final readonly class NeedsClearing
{
    /** @param list<string> $codes */
    public function __construct(
        public array $codes = [],
        public bool $allAllergies = false,
    ) {}

    public static function none(): self
    {
        return new self();
    }

    public function isEmpty(): bool
    {
        return $this->codes === [] && !$this->allAllergies;
    }
}
