<?php

namespace App\Tests\Support;

use App\Service\Billing\StripeGatewayInterface;

/**
 * Test-env StripeGatewayInterface (config/services.yaml, when@test): never
 * talks to Stripe. State is static so it survives the test client's kernel
 * reboots between requests — call reset() in setUp().
 */
class FakeStripeGateway implements StripeGatewayInterface
{
    /** The connected account this copy acts on (forAccount()); null = the platform. */
    private ?string $account = null;

    public function forAccount(?string $accountId): self
    {
        $copy = clone $this;
        $copy->account = $accountId;

        return $copy;
    }

    /** Which account each call went to (self::$accountLog). */
    private function log(string $method): void
    {
        self::$accountLog[] = [$method, $this->account];
    }

    /** @var array<string, array<string, mixed>> Objects "stored in Stripe", by id. */
    public static array $objects = [];

    /** @var list<array<string, mixed>> */
    public static array $checkoutParams = [];

    /** @var list<string> */
    public static array $createdCustomers = [];

    /** @var list<string> */
    public static array $portalCustomers = [];

    /** @var list<string> */
    public static array $portalReturnUrls = [];

    /** @var list<array<string, mixed>|null> */
    public static array $portalFlows = [];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> Writes: [method, id, params]. */
    public static array $calls = [];

    /** @var list<array<string, mixed>> What listInvoices() returns, newest first. */
    public static array $invoices = [];

    /** @var array<string, array<string, mixed>> Connected accounts by id: what retrieveConnectedAccount() returns. */
    public static array $accounts = [];

    /** @var list<array<string, mixed>> Params of every createConnectedAccount(). */
    public static array $accountParams = [];

    /** @var list<array{0: string, 1: string, 2: string}> Onboarding links: [account, return_url, refresh_url]. */
    public static array $accountLinks = [];

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> Connected-account writes: [method, account, params]. */
    public static array $connectCalls = [];

    /** @var list<array{0: string, 1: ?string}> Every call: [method, connected account or null for the platform]. */
    public static array $accountLog = [];

    public static bool $fail = false;

    public static bool $failInvoices = false;

    /** Thrown by every retrieve*() while set, like the real Stripe client would (e.g. ApiConnectionException). */
    public static ?\Throwable $retrieveFailure = null;

    /**
     * Checkout Sessions created (createCheckoutSession()): id, customer,
     * account, status (open → expired by expireCheckoutSession()).
     *
     * @var array<string, array{id: string, customer: ?string, account: ?string, status: string}>
     */
    public static array $sessions = [];

    /** Makes expireCheckoutSession() throw (the session is being paid in another tab). */
    public static ?\Throwable $expireFailure = null;

    public static function reset(): void
    {
        self::$objects = [];
        self::$checkoutParams = [];
        self::$createdCustomers = [];
        self::$portalCustomers = [];
        self::$portalReturnUrls = [];
        self::$portalFlows = [];
        self::$calls = [];
        self::$invoices = [];
        self::$accounts = [];
        self::$accountParams = [];
        self::$accountLinks = [];
        self::$connectCalls = [];
        self::$accountLog = [];
        self::$fail = false;
        self::$failInvoices = false;
        self::$retrieveFailure = null;
        self::$sessions = [];
        self::$expireFailure = null;
    }

    public function createCustomer(string $email, string $name, array $metadata): string
    {
        $this->log('createCustomer');
        $this->maybeFail();
        $id = 'cus_fake_' . (count(self::$createdCustomers) + 1) . '_' . implode('_', $metadata);
        self::$createdCustomers[] = $id;

        return $id;
    }

    public function createCheckoutSession(array $params): string
    {
        $this->log('createCheckoutSession');
        $this->maybeFail();
        self::$checkoutParams[] = $params;
        $id = 'cs_fake_' . count(self::$checkoutParams);
        self::$sessions[$id] = ['id' => $id, 'customer' => $params['customer'] ?? null, 'account' => $this->account, 'status' => 'open'];

        return 'https://checkout.stripe.test/session/' . count(self::$checkoutParams);
    }

    public function listOpenCheckoutSessions(string $customerId): array
    {
        $this->log('listOpenCheckoutSessions');
        $this->maybeFail();

        return array_values(array_filter(
            self::$sessions,
            fn (array $session): bool => $session['status'] === 'open' && $session['customer'] === $customerId && $session['account'] === $this->account,
        ));
    }

    public function expireCheckoutSession(string $id): void
    {
        $this->log('expireCheckoutSession');
        if (self::$expireFailure !== null) {
            throw self::$expireFailure;
        }
        self::$calls[] = ['expireCheckoutSession', $id, []];
        self::$sessions[$id]['status'] = 'expired';
    }

    public function retrieveCheckoutSession(string $id): array
    {
        if (self::$retrieveFailure !== null) {
            throw self::$retrieveFailure;
        }
        $this->log('retrieveCheckoutSession');
        return self::$objects[$id] ?? throw new \RuntimeException("No fake object $id");
    }

    public function retrieveInvoice(string $id): array
    {
        if (self::$retrieveFailure !== null) {
            throw self::$retrieveFailure;
        }
        $this->log('retrieveInvoice');
        return self::$objects[$id] ?? throw new \RuntimeException("No fake object $id");
    }

    public function retrieveSubscription(string $id, array $expand = []): array
    {
        if (self::$retrieveFailure !== null) {
            throw self::$retrieveFailure;
        }
        $this->log('retrieveSubscription');
        $this->maybeFail();

        $subscription = self::$objects[$id] ?? throw new \RuntimeException("No fake object $id");
        // expand latest_invoice: the invoice object instead of its id, as Stripe does.
        if (in_array('latest_invoice', $expand, true) && is_string($subscription['latest_invoice'] ?? null) && isset(self::$objects[$subscription['latest_invoice']])) {
            $subscription['latest_invoice'] = self::$objects[$subscription['latest_invoice']];
        }

        return $subscription;
    }

    /**
     * Applies the few params StripeBilling sends, the way Stripe would: an
     * item with an id is changed (price, quantity) or deleted, one without
     * is added.
     */
    public function updateSubscription(string $id, array $params): array
    {
        $this->log('updateSubscription');
        $this->maybeFail();
        self::$calls[] = ['updateSubscription', $id, $params];
        $subscription = &self::$objects[$id];
        foreach ($params['items'] ?? [] as $item) {
            if (!isset($item['id'])) {
                $subscription['items']['data'][] = ['id' => 'si_added_' . count(self::$calls), 'price' => self::$objects[$item['price']] ?? ['id' => $item['price']], 'quantity' => $item['quantity'] ?? 1];
                continue;
            }
            foreach ($subscription['items']['data'] as $i => &$existing) {
                if ($existing['id'] !== $item['id']) {
                    continue;
                }
                if ($item['deleted'] ?? false) {
                    unset($subscription['items']['data'][$i]);
                } else {
                    if (isset($item['price'])) {
                        $existing['price'] = self::$objects[$item['price']] ?? ['id' => $item['price']];
                    }
                    if (isset($item['quantity'])) {
                        $existing['quantity'] = $item['quantity'];
                    }
                }
            }
            unset($existing);
            $subscription['items']['data'] = array_values($subscription['items']['data']);
        }
        if (array_key_exists('cancel_at_period_end', $params)) {
            $subscription['cancel_at_period_end'] = $params['cancel_at_period_end'];
            $subscription['cancel_at'] = $params['cancel_at_period_end'] ? $subscription['items']['data'][0]['current_period_end'] ?? 1 : null;
        }
        if (array_key_exists('cancel_at', $params)) {
            $subscription['cancel_at'] = $params['cancel_at'] === '' ? null : $params['cancel_at'];
        }
        if (array_key_exists('pause_collection', $params)) {
            $subscription['pause_collection'] = $params['pause_collection'] === '' ? null : $params['pause_collection'];
        }
        if (isset($params['default_payment_method'])) {
            $subscription['default_payment_method'] = self::$objects[$params['default_payment_method']] ?? $params['default_payment_method'];
        }

        return $subscription;
    }

    public function cancelSubscription(string $id): array
    {
        $this->log('cancelSubscription');
        $this->maybeFail();
        self::$calls[] = ['cancelSubscription', $id, []];
        self::$objects[$id]['status'] = 'canceled';

        return self::$objects[$id];
    }

    public function retrieveCustomer(string $id): array
    {
        $this->log('retrieveCustomer');
        $this->maybeFail();

        return self::$objects[$id] ?? ['id' => $id, 'invoice_settings' => ['default_payment_method' => null]];
    }

    public function retrievePrice(string $id): array
    {
        $this->log('retrievePrice');
        $this->maybeFail();

        return self::$objects[$id] ?? throw new \RuntimeException("No fake object $id");
    }

    public function listInvoices(string $customerId, int $limit): array
    {
        $this->log('listInvoices');
        if (self::$failInvoices) {
            throw new \RuntimeException('Fake Stripe invoices failure');
        }

        return array_slice(self::$invoices, 0, $limit);
    }

    public function retrieveSubscriptionSchedule(string $id): array
    {
        $this->log('retrieveSubscriptionSchedule');
        $this->maybeFail();

        return self::$objects[$id] ?? throw new \RuntimeException("No fake object $id");
    }

    /** Only from_subscription: one phase, the current period. */
    public function createSubscriptionSchedule(array $params): array
    {
        $this->log('createSubscriptionSchedule');
        $this->maybeFail();
        self::$calls[] = ['createSubscriptionSchedule', '', $params];
        $subscription = &self::$objects[$params['from_subscription']];
        $item = $subscription['items']['data'][0];
        $id = 'sub_sched_' . count(self::$calls);
        $subscription['schedule'] = $id;

        return self::$objects[$id] = ['id' => $id, 'subscription' => $subscription['id'], 'phases' => [[
            'start_date' => $item['current_period_start'] ?? 0,
            'end_date'   => $item['current_period_end'] ?? 0,
            'items'      => [['price' => $item['price']['id'], 'quantity' => 1]],
        ]]];
    }

    public function updateSubscriptionSchedule(string $id, array $params): array
    {
        $this->log('updateSubscriptionSchedule');
        $this->maybeFail();
        self::$calls[] = ['updateSubscriptionSchedule', $id, $params];
        $phases = $params['phases'];
        // Stripe fills in a phase's start_date from the previous end_date.
        foreach ($phases as $i => &$phase) {
            $phase['start_date'] ??= $phases[$i - 1]['end_date'];
        }
        self::$objects[$id]['phases'] = $phases;

        return self::$objects[$id];
    }

    public function releaseSubscriptionSchedule(string $id): void
    {
        $this->log('releaseSubscriptionSchedule');
        $this->maybeFail();
        self::$calls[] = ['releaseSubscriptionSchedule', $id, []];
        self::$objects[self::$objects[$id]['subscription']]['schedule'] = null;
    }

    public function createPortalSession(string $customerId, string $returnUrl, ?array $flowData = null): string
    {
        $this->log('createPortalSession');
        $this->maybeFail();
        self::$portalCustomers[] = $customerId;
        self::$portalReturnUrls[] = $returnUrl;
        self::$portalFlows[] = $flowData;

        return 'https://billing.stripe.test/portal/' . $customerId;
    }

    public function createConnectedAccount(array $params): string
    {
        $this->maybeFail();
        self::$accountParams[] = $params;
        $id = 'acct_fake_' . count(self::$accountParams);
        self::connectedAccount($id, false);

        return $id;
    }

    public function retrieveConnectedAccount(string $accountId): array
    {
        if (self::$retrieveFailure !== null) {
            throw self::$retrieveFailure;
        }
        $this->maybeFail();

        return self::$accounts[$accountId] ?? throw new \RuntimeException("No fake account $accountId");
    }

    public function createAccountOnboardingLink(string $accountId, string $returnUrl, string $refreshUrl): string
    {
        $this->maybeFail();
        self::$accountLinks[] = [$accountId, $returnUrl, $refreshUrl];

        return 'https://connect.stripe.test/setup/' . $accountId . '/' . count(self::$accountLinks);
    }

    public function createConnectedProduct(string $accountId, array $params): string
    {
        $this->maybeFail();
        self::$connectCalls[] = ['createProduct', $accountId, $params];

        return 'prod_fake_' . count(self::$connectCalls);
    }

    public function createConnectedPrice(string $accountId, array $params): string
    {
        $this->maybeFail();
        self::$connectCalls[] = ['createPrice', $accountId, $params];

        return 'price_fake_' . count(self::$connectCalls);
    }

    public function deactivateConnectedPrice(string $accountId, string $priceId): void
    {
        $this->maybeFail();
        self::$connectCalls[] = ['deactivatePrice', $accountId, ['price' => $priceId]];
    }

    /** A v2 connected account, card payments active or still restricted (only the fields ResellerConnect reads). */
    public static function connectedAccount(string $id, bool $cardPaymentsActive): array
    {
        return self::$accounts[$id] = [
            'id' => $id,
            'object' => 'v2.core.account',
            'configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['status' => $cardPaymentsActive ? 'active' : 'restricted']]]],
        ];
    }

    /** A subscription as Stripe would return it (only the fields StripeBilling reads). */
    public static function subscription(string $id, int $restaurantId, string $priceId, string $customer = 'cus_x'): array
    {
        return self::$objects[$id] = [
            'id' => $id,
            'customer' => $customer,
            'status' => 'active',
            'metadata' => ['restaurant_id' => (string) $restaurantId],
            'items' => ['data' => [['id' => 'si_' . $id, 'price' => self::$objects[$priceId] ?? ['id' => $priceId], 'quantity' => 1]]],
            'cancel_at_period_end' => false,
            'cancel_at' => null,
            'trial_end' => null,
            'schedule' => null,
            'default_payment_method' => null,
            'pause_collection' => null,
            'latest_invoice' => null,
        ];
    }

    /** A reseller's subscription: the base plan, plus the extra-restaurants line when $extra > 0. */
    public static function resellerSubscription(string $id, int $resellerId, string $basePriceId, string $extraPriceId, int $extra, string $customer = 'cus_x'): array
    {
        self::subscription($id, 0, $basePriceId, $customer);
        self::$objects[$id]['metadata'] = ['reseller_id' => (string) $resellerId];
        if ($extra > 0) {
            self::$objects[$id]['items']['data'][] = ['id' => 'si_extra_' . $id, 'price' => self::$objects[$extraPriceId] ?? ['id' => $extraPriceId], 'quantity' => $extra];
        }

        return self::$objects[$id];
    }

    /** A recurring EUR price; store it before subscription() so the subscription embeds it. */
    public static function price(string $id, int $unitAmount, string $interval): array
    {
        return self::$objects[$id] = ['id' => $id, 'unit_amount' => $unitAmount, 'currency' => 'eur', 'recurring' => ['interval' => $interval]];
    }

    /** A card payment method; $created tells which one is newer. */
    public static function card(string $id, string $last4, int $created, string $brand = 'visa'): array
    {
        return self::$objects[$id] = ['id' => $id, 'created' => $created, 'card' => ['brand' => $brand, 'last4' => $last4, 'exp_month' => 4, 'exp_year' => 2030]];
    }

    /** A paid invoice for $subscriptionId covering up to $periodEnd. */
    public static function invoice(string $id, string $subscriptionId, int $periodEnd, int $amountPaid, int $paidAt, string $status = 'paid'): array
    {
        return self::$objects[$id] = [
            'id' => $id,
            'status' => $status,
            'amount_paid' => $amountPaid,
            'status_transitions' => ['paid_at' => $paidAt],
            'parent' => ['subscription_details' => ['subscription' => $subscriptionId]],
            'lines' => ['data' => [['period' => ['start' => $paidAt, 'end' => $periodEnd]]]],
        ];
    }

    private function maybeFail(): void
    {
        if (self::$fail) {
            throw new \RuntimeException('Fake Stripe failure');
        }
    }
}
