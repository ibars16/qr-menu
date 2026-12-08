<?php

namespace App\Tests\Command;

use App\Entity\Reseller;
use App\Entity\Restaurant;
use App\Tests\Support\FakeStripeGateway;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * app:billing:reconcile (StripeBilling::reconcile()): a renewal Stripe
 * charged whose invoice.paid never arrived is applied anyway. Only
 * customers whose renewal is overdue (paidUntil passed in the last
 * RECONCILE_WINDOW_DAYS, subscription live and not set to cancel) are asked
 * to Stripe — 1 call each, 2 more only when there's something to apply.
 * Stripe is always FakeStripeGateway.
 */
final class ReconcileStripeBillingCommandTest extends KernelTestCase
{
    private const ACCOUNT = 'acct_reconcile_test';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        FakeStripeGateway::reset();
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        $conn = $this->em->getConnection();
        $conn->executeStatement("DELETE FROM restaurant WHERE slug LIKE 'reconcile-test-%'");
        $conn->executeStatement("DELETE FROM reseller WHERE name LIKE 'Reconcile Test%'");
        FakeStripeGateway::reset();

        parent::tearDown();
    }

    /** Paid by card once; its subscription $subscription live in Stripe, paidUntil = $paidUntil. */
    private function restaurant(string $name, string $subscription, string $paidUntil, ?string $account = null): Restaurant
    {
        $restaurant = new Restaurant();
        $restaurant->setName($name);
        $restaurant->setSlug('reconcile-test-' . uniqid());
        $restaurant->setPlan(Restaurant::PLAN_MONTHLY);
        (new \ReflectionProperty(Restaurant::class, 'lastPaidAt'))->setValue($restaurant, new \DateTimeImmutable('today -40 days'));
        (new \ReflectionProperty(Restaurant::class, 'paidUntil'))->setValue($restaurant, new \DateTimeImmutable($paidUntil));
        $restaurant->setStripeCustomerId('cus_' . $subscription);
        $restaurant->setStripeSubscriptionId($subscription);
        $restaurant->setStripeAccountId($account);
        $this->em->persist($restaurant);
        $this->em->flush();
        FakeStripeGateway::subscription($subscription, $restaurant->getId(), 'price_test_monthly', 'cus_' . $subscription);

        return $restaurant;
    }

    /** Its renewal, in Stripe as the subscription's latest invoice. */
    private static function renewal(string $subscription, string $status = 'paid', string $periodEnd = 'today +29 days'): void
    {
        FakeStripeGateway::invoice('in_' . $subscription, $subscription, strtotime($periodEnd), 3999, strtotime('today -1 day'), $status);
        FakeStripeGateway::$objects[$subscription]['latest_invoice'] = 'in_' . $subscription;
    }

    private function reconcile(): CommandTester
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:billing:reconcile'));
        $tester->execute([]);
        $this->em->clear();

        return $tester;
    }

    private function paidUntil(Restaurant|Reseller $customer): string
    {
        return $this->em->find($customer::class, $customer->getId())->getPaidUntil()->format('Y-m-d');
    }

    /** @return list<string> */
    private static function stripeCalls(): array
    {
        return array_column(FakeStripeGateway::$accountLog, 0);
    }

    public function testPaidRenewalWhoseWebhookNeverArrivedIsApplied(): void
    {
        $restaurant = $this->restaurant('Reconcile Test Lost', 'sub_rec_lost', 'today -2 days');
        self::renewal('sub_rec_lost');

        $tester = $this->reconcile();

        $tester->assertCommandIsSuccessful();
        self::assertSame((new \DateTimeImmutable('today +29 days'))->format('Y-m-d'), $this->paidUntil($restaurant));
        self::assertStringContainsString('Restaurante Reconcile Test Lost: pago aplicado', $tester->getDisplay());
        self::assertSame(['retrieveSubscription', 'retrieveInvoice', 'retrieveSubscription'], self::stripeCalls(), '3 calls');

        // Again: nothing overdue any more, Stripe not asked.
        FakeStripeGateway::$accountLog = [];
        $this->reconcile();
        self::assertSame([], self::stripeCalls());
    }

    /** Off already (grace over) but paid: back on. */
    public function testPausedCustomerWhoPaidIsTurnedBackOn(): void
    {
        $restaurant = $this->restaurant('Reconcile Test Paused', 'sub_rec_paused', 'today -5 days');
        self::assertTrue($restaurant->isExpired());
        self::renewal('sub_rec_paused');

        $this->reconcile();

        self::assertFalse($this->em->find(Restaurant::class, $restaurant->getId())->isExpired());
    }

    public function testUnpaidRenewalChangesNothingWithOneCall(): void
    {
        $restaurant = $this->restaurant('Reconcile Test Unpaid', 'sub_rec_unpaid', 'today -1 day');
        self::renewal('sub_rec_unpaid', 'open');

        $tester = $this->reconcile();

        $tester->assertCommandIsSuccessful();
        self::assertSame((new \DateTimeImmutable('today -1 day'))->format('Y-m-d'), $this->paidUntil($restaurant));
        self::assertSame(['retrieveSubscription'], self::stripeCalls());
        self::assertStringContainsString('Revisados 1. Terminado.', $tester->getDisplay());
    }

    public function testOnlyOverdueRenewalsAreAsked(): void
    {
        $this->restaurant('Reconcile Test Current', 'sub_rec_current', 'today');
        $this->restaurant('Reconcile Test Old', 'sub_rec_old', 'today -11 days');
        $cancelled = $this->restaurant('Reconcile Test Cancelled', 'sub_rec_cancelled', 'today -2 days');
        $cancelled->setStripeCancelPending(true);
        $byHand = $this->restaurant('Reconcile Test By Hand', 'sub_rec_hand', 'today -2 days');
        $byHand->setStripeSubscriptionId(null);
        $this->em->flush();

        $tester = $this->reconcile();

        self::assertSame([], self::stripeCalls());
        self::assertStringContainsString('Revisados 0.', $tester->getDisplay());
    }

    public function testResellerRestaurantIsAskedInItsResellersAccount(): void
    {
        $reseller = new Reseller('Reconcile Test Agency');
        $reseller->markPaid(Reseller::PLAN_MONTHLY);
        $reseller->setConnectAccountId(self::ACCOUNT);
        $this->em->persist($reseller);
        $this->em->flush();
        $restaurant = $this->restaurant('Reconcile Test Connected', 'sub_rec_connected', 'today -2 days', self::ACCOUNT);
        $restaurant->setReseller($reseller);
        $this->em->flush();
        FakeStripeGateway::price('price_rec_connected', 1500, 'month');
        FakeStripeGateway::$objects['sub_rec_connected']['items']['data'][0]['price'] = FakeStripeGateway::$objects['price_rec_connected'];
        self::renewal('sub_rec_connected');

        $this->reconcile();

        self::assertSame((new \DateTimeImmutable('today +29 days'))->format('Y-m-d'), $this->paidUntil($restaurant));
        self::assertContains(['retrieveSubscription', self::ACCOUNT], FakeStripeGateway::$accountLog);
        self::assertNotContains(['retrieveSubscription', null], FakeStripeGateway::$accountLog);
    }

    public function testResellerRenewalIsApplied(): void
    {
        $reseller = new Reseller('Reconcile Test Paying Agency');
        $reseller->markPaid(Reseller::PLAN_MONTHLY);
        (new \ReflectionProperty(Reseller::class, 'paidUntil'))->setValue($reseller, new \DateTimeImmutable('today -2 days'));
        $reseller->setStripeCustomerId('cus_rec_reseller');
        $reseller->setStripeSubscriptionId('sub_rec_reseller');
        $this->em->persist($reseller);
        $this->em->flush();
        FakeStripeGateway::resellerSubscription('sub_rec_reseller', $reseller->getId(), 'price_test_reseller_monthly', 'price_test_reseller_extra_monthly', 0, 'cus_rec_reseller');
        self::renewal('sub_rec_reseller');

        $tester = $this->reconcile();

        self::assertSame((new \DateTimeImmutable('today +29 days'))->format('Y-m-d'), $this->paidUntil($reseller));
        self::assertStringContainsString('Revendedor Reconcile Test Paying Agency: pago aplicado', $tester->getDisplay());
    }

    public function testOneFailureDoesNotStopTheOthers(): void
    {
        $broken = $this->restaurant('Reconcile Test Broken', 'sub_rec_broken', 'today -2 days');
        unset(FakeStripeGateway::$objects['sub_rec_broken']);
        $fine = $this->restaurant('Reconcile Test Fine', 'sub_rec_fine', 'today -2 days');
        self::renewal('sub_rec_fine');

        $tester = $this->reconcile();

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('Restaurante Reconcile Test Broken: ERROR', $tester->getDisplay());
        self::assertSame((new \DateTimeImmutable('today +29 days'))->format('Y-m-d'), $this->paidUntil($fine));
        self::assertSame((new \DateTimeImmutable('today -2 days'))->format('Y-m-d'), $this->paidUntil($broken));
    }
}
