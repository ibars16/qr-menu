<?php

namespace App\Service;

use App\Entity\Restaurant;
use App\Service\DishPhoto\DishPhotoQuota;

/**
 * The one rule for whether a restaurant may use the AI (dish photos,
 * "Mejorar con IA", menu import, Smart Waiter, translations, changing the
 * menu's main language). Asked by EventSubscriber\AiAccessGate for every
 * /admin action marked #[Attribute\RequiresAi], and directly by the few
 * places that aren't a whole action of their own: the public chat and
 * warm-translations, the background menu import and the main-language
 * change started from Configuración.
 *
 * - Up to date (Restaurant::isExpired() false, card-renewal grace
 *   included): everything.
 * - A reseller's restaurant awaiting its first payment ("Pendiente de
 *   pago"), not archived and its reseller up to date: only the menu import
 *   (its reseller or the super-admin, "como" the owner, is preparing the
 *   menu — the owner alone can't reach /admin then, SubscriptionGate): the
 *   upload, the background processing and translating that import into
 *   the main language ("Traducir al…", also IMPORT).
 * - Off but never paid (lastPaidAt null: trial over, "Pendiente de
 *   pago"), not archived and its reseller (if any) up to date: the free
 *   AI photos (generate and "Mejorar con IA", one shared allowance) while
 *   any of DishPhotoQuota::TRIAL_LIMIT are left. DishPhotoQuota::reserve()
 *   still counts each one.
 * - Anything else that's off (expired after paying, deactivated,
 *   archived, reseller expired): nothing, for anyone.
 */
final class AiAccess
{
    public const IMPORT          = 'import';
    public const PHOTOS          = 'photos';
    public const SMART_WAITER    = 'smart_waiter';
    public const TRANSLATIONS    = 'translations';
    public const LANGUAGE_CHANGE = 'language_change';

    public function __construct(
        private readonly DishPhotoQuota $photoQuota,
    ) {
    }

    /**
     * Whether the restaurant's AI calls go with the paid API keys
     * (AI\AiKeyScope, AIProviderFactory) or the free ones:
     *
     * - A reseller's restaurant: paid while its reseller is up to date and
     *   it isn't archived — also while it awaits its first payment (the
     *   reseller preparing its menu) — unless its owner is on a card free
     *   trial that was never paid.
     * - Anyone else's: paid once it has paid at least once and while it
     *   isn't off (Restaurant::isExpired()). On its free trial, free.
     */
    public static function usesPaidKeys(Restaurant $restaurant): bool
    {
        $reseller = $restaurant->getReseller();
        if ($reseller !== null) {
            return !$reseller->isExpired()
                && !$restaurant->isArchived()
                && ($restaurant->getLastPaidAt() !== null || !$restaurant->isTrialActive());
        }

        return !$restaurant->isExpired() && $restaurant->getLastPaidAt() !== null;
    }

    public function allows(Restaurant $restaurant, string $feature): bool
    {
        if (!$restaurant->isExpired()) {
            return true;
        }
        if ($restaurant->isArchived() || $restaurant->getReseller()?->isExpired()) {
            return false;
        }

        return match ($feature) {
            self::IMPORT => $restaurant->isAwaitingFirstPayment(),
            self::PHOTOS => DishPhotoQuota::isLimited($restaurant) && $this->photoQuota->trialRemaining($restaurant) > 0,
            default      => false,
        };
    }
}
