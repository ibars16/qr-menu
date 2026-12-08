<?php

namespace App\Tests\Entity;

use App\Entity\Reseller;
use App\Entity\Restaurant;
use PHPUnit\Framework\TestCase;

/**
 * A reseller gets the same card-renewal grace as a restaurant
 * (PaidPeriodTrait::isInCardRenewalGrace()): its card renewal failing
 * keeps it — and so its restaurants — on until paidUntil + 3 days. Never
 * before its first payment, paying by hand or with its subscription set
 * to cancel.
 */
final class ResellerCardRenewalGraceTest extends TestCase
{
    private const TODAY = '2026-11-15';

    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::TODAY);
    }

    private static function set(Reseller $reseller, string $property, mixed $value): void
    {
        (new \ReflectionProperty(Reseller::class, $property))->setValue($reseller, $value);
    }

    /** Paid by card once, its subscription still live, paidUntil = $paidUntil. */
    private static function byCard(string $paidUntil): Reseller
    {
        $reseller = new Reseller('Grace Test Agency');
        $reseller->setPlan(Reseller::PLAN_MONTHLY);
        self::set($reseller, 'lastPaidAt', new \DateTimeImmutable('2026-10-01'));
        self::set($reseller, 'paidUntil', new \DateTimeImmutable($paidUntil));
        $reseller->setStripeSubscriptionId('sub_reseller_grace');

        return $reseller;
    }

    public function testFailedRenewalKeepsItOnForThreeDays(): void
    {
        foreach (['2026-11-15', '2026-11-14', '2026-11-13', '2026-11-12'] as $paidUntil) {
            self::assertFalse(self::byCard($paidUntil)->isExpired(self::today()), $paidUntil);
        }
        self::assertTrue(self::byCard('2026-11-14')->isInCardRenewalGrace(self::today()));
    }

    public function testOffOnTheFourthDay(): void
    {
        self::assertTrue(self::byCard('2026-11-11')->isExpired(self::today()));
    }

    public function testItsRestaurantsStayOnDuringTheGrace(): void
    {
        $restaurant = new Restaurant();
        $restaurant->markPaid(Restaurant::PLAN_MONTHLY, self::today());
        $restaurant->setReseller(self::byCard('2026-11-13'));
        self::assertFalse($restaurant->isExpired(self::today()));

        $restaurant->setReseller(self::byCard('2026-11-11'));
        self::assertTrue($restaurant->isExpired(self::today()));
    }

    public function testNeverPaidHasNoGrace(): void
    {
        $reseller = new Reseller('Grace Test Agency');
        self::set($reseller, 'paidUntil', new \DateTimeImmutable('2026-11-14'));
        $reseller->setStripeSubscriptionId('sub_reseller_new');

        self::assertTrue($reseller->isExpired(self::today()));
    }

    public function testPaidByHandHasNoGrace(): void
    {
        $reseller = self::byCard('2026-11-14');
        $reseller->setStripeSubscriptionId(null);

        self::assertTrue($reseller->isExpired(self::today()));
    }

    public function testCancelledSubscriptionHasNoGrace(): void
    {
        $reseller = self::byCard('2026-11-14');
        $reseller->setStripeCancelPending(true);

        self::assertTrue($reseller->isExpired(self::today()));
    }
}
