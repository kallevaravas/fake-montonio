<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The orders, refunds and payment links, as Montonio runs them. An order starts PENDING; the customer pays it on the
 * payment page (PAID), or a bank answers later (AUTHORIZED, then PAID; or PAID, then VOIDED), or nobody pays it before
 * it expires (ABANDONED). A refund starts PENDING and is SUCCESSFUL after FAKE_MONTONIO_PROCESSING_SECONDS; the order
 * becomes PARTIALLY_REFUNDED or REFUNDED. Every change of an order's status and of a refund's status queues a webhook.
 */
final class Gateway
{
    /** Every paymentStatus Montonio names */
    public const STATUSES = ['PENDING', 'PAID', 'AUTHORIZED', 'VOIDED', 'PARTIALLY_REFUNDED', 'REFUNDED', 'ABANDONED'];

    /** The statuses of a paid order: its merchant reference cannot be paid again (409 ALREADY_PAID_FOR) */
    public const PAID = ['PAID', 'AUTHORIZED', 'PARTIALLY_REFUNDED', 'REFUNDED'];

    /** Every refund status Montonio names */
    public const REFUND_STATUSES = ['PENDING', 'PROCESSING', 'SUCCESSFUL', 'REJECTED', 'CANCELED'];

    /** The payment page's buttons: pay, a bank that authorizes now and pays later, a bank that voids later, cancel */
    public const OUTCOMES = ['pay', 'authorize', 'void_later', 'cancel'];

    /** How long the token on the customer's return address stays valid */
    private const RETURN_TOKEN_SECONDS = 3600;

    /**
     * @param Store $store
     * @param Webhooks $webhooks
     * @param Clock $clock
     * @param Config $config
     * @param Methods $methods
     */
    public function __construct(
        private readonly Store $store,
        private readonly Webhooks $webhooks,
        private readonly Clock $clock,
        private readonly Config $config,
        public readonly Methods $methods,
    ) {
    }

    /**
     * Creates an order, or updates the store's order with the same merchant reference as Montonio does; that order
     * keeps its UUID and waits for payment again. A merchant reference whose order is paid is refused.
     *
     * @param array<string, mixed> $values from Validate::order()
     * @param string $baseUrl the fake's address for the order's links
     * @param array<string, mixed> $request the token's payload as received
     * @param string|null $link the payment link's UUID when the order comes from one
     * @return array<string, mixed> the order
     */
    public function createOrder(array $values, string $baseUrl, array $request, ?string $link = null): array
    {
        $now = $this->clock->now();
        $existing = $this->store->orderByReference($this->config->accessKey, (string)$values['merchant_reference']);
        if ($existing !== null && in_array($existing['status'], self::PAID, true)) {
            throw new ApiError(409, 'ALREADY_PAID_FOR');
        }
        $row = [
            'merchant_reference' => $values['merchant_reference'],
            'status' => 'PENDING',
            'grand_total' => $values['grand_total'],
            'currency' => $values['currency'],
            'locale' => $values['locale'],
            'method' => $values['method'],
            'method_display' => $values['method_display'],
            'method_options' => json_encode((object)$values['method_options'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'provider_code' => $values['method'] === 'paymentInitiation' ? $values['provider_code'] : null,
            'provider_country' => $values['method'] === 'paymentInitiation' ? $values['provider_country'] : null,
            'intent_uuid' => Ids::uuid(),
            'return_url' => $values['return_url'],
            'notification_url' => $values['notification_url'],
            'billing' => $values['billing'] !== null ? json_encode($values['billing'], JSON_UNESCAPED_UNICODE) : null,
            'shipping' => $values['shipping'] !== null ? json_encode($values['shipping'], JSON_UNESCAPED_UNICODE) : null,
            'line_items' => $values['line_items'] !== null ? json_encode($values['line_items'], JSON_UNESCAPED_UNICODE) : null,
            'expires_at' => Time::iso($now->modify('+' . (int)$values['expires_in'] . ' minutes')),
            'next_status' => null,
            'next_at' => null,
            'base_url' => rtrim($baseUrl, '/'),
            'request' => json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'updated_at' => Time::iso($now),
            'paid_at' => null,
        ];
        if ($existing !== null) {
            $this->store->update('orders', (string)$existing['uuid'], $row);

            return (array)$this->store->order((string)$existing['uuid']);
        }
        $uuid = Ids::uuid();
        $this->store->insert('orders', $row + [
            'uuid' => $uuid,
            'access_key' => $this->config->accessKey,
            'payment_link_uuid' => $link,
            'created_at' => Time::iso($now),
        ]);

        return (array)$this->store->order($uuid);
    }

    /**
     * The customer's button on the payment page. Only a waiting order takes it; a second click changes nothing and
     * sends no second webhook. Cancel leaves the order waiting: the customer goes back to the shop, and the order is
     * ABANDONED when its time is up.
     *
     * @param array<string, mixed> $order
     * @param string $outcome one of OUTCOMES
     * @param string|null $bank the bank's code, for a bank payment
     * @return array{order: array<string, mixed>, deliver: int|null} deliver: the webhook to send before the customer
     *                                                               goes back (sync mode)
     */
    public function outcome(array $order, string $outcome, ?string $bank): array
    {
        $uuid = (string)$order['uuid'];
        if ($outcome === 'cancel' || $order['status'] !== 'PENDING') {
            return ['order' => $order, 'deliver' => null];
        }
        $isBank = $order['method'] === 'paymentInitiation';
        if (!in_array($outcome, self::OUTCOMES, true) || (!$isBank && $outcome !== 'pay') || ($isBank && $bank === null)) {
            throw new \InvalidArgumentException("Gateway::outcome: {$outcome} is not possible for this order");
        }
        $now = $this->clock->now();
        $changes = ['updated_at' => Time::iso($now)];
        if ($isBank) {
            $changes['provider_code'] = $bank;
            $changes['provider_country'] = $this->bankCountry($order, (string)$bank);
        }
        if ($outcome === 'authorize') {
            // The bank signed the payment but settles it later (Montonio's opt-in AUTHORIZED); advance() pays it
            $changes += ['status' => 'AUTHORIZED', 'next_status' => 'PAID', 'next_at' => Time::iso($now->modify('+' . $this->config->processingSeconds . ' seconds'))];
        } else {
            $changes += ['status' => 'PAID', 'paid_at' => Time::iso($now)];
            if ($outcome === 'void_later') {
                // The bank rejects the paid order later, Montonio's rare VOIDED; advance() voids it
                $changes += ['next_status' => 'VOIDED', 'next_at' => Time::iso($now->modify('+' . $this->config->processingSeconds . ' seconds'))];
            }
        }
        if (!$this->store->update('orders', $uuid, $changes, ['PENDING'])) {
            return ['order' => (array)$this->store->order($uuid), 'deliver' => null];
        }
        $order = (array)$this->store->order($uuid);
        $sync = $this->config->webhookMode === 'sync';
        $id = $this->webhooks->queue('order', $order, $this->tokenPayload($order), null, $sync);

        return ['order' => $order, 'deliver' => $sync ? $id : null];
    }

    /**
     * The worker's round of the orders and refunds: the later bank answers that are due, the orders whose time is up,
     * and the refunds whose processing is done, each with its webhooks for the worker.
     *
     * @return int how many orders and refunds changed
     */
    public function advance(): int
    {
        $now = Time::iso($this->clock->now());
        $count = 0;
        foreach ($this->store->dueOrders($now) as $order) {
            $from = $order['next_status'] === 'PAID' ? 'AUTHORIZED' : 'PAID';
            $changes = ['status' => $order['next_status'], 'next_status' => null, 'next_at' => null, 'updated_at' => $now];
            if ($order['next_status'] === 'PAID') {
                $changes['paid_at'] = $now;
            }
            if ($this->store->update('orders', (string)$order['uuid'], $changes, [$from])) {
                $this->queueOrder((string)$order['uuid'], false);
                $count++;
            } else {
                // A test or a refund moved the order on meanwhile: the later answer is dropped
                $this->store->update('orders', (string)$order['uuid'], ['next_status' => null, 'next_at' => null]);
            }
        }
        foreach ($this->store->expiredOrders($now) as $order) {
            if ($this->store->update('orders', (string)$order['uuid'], ['status' => 'ABANDONED', 'updated_at' => $now], ['PENDING'])) {
                $this->queueOrder((string)$order['uuid'], false);
                $count++;
            }
        }
        foreach ($this->store->dueRefunds($now) as $refund) {
            if ($this->store->update('refunds', (string)$refund['uuid'], ['status' => 'SUCCESSFUL', 'next_at' => null, 'updated_at' => $now], ['PENDING'])) {
                $this->refundChanged((string)$refund['uuid'], false, true);
                $count++;
            }
        }

        return $count;
    }

    /**
     * Creates a refund of a paid order: PENDING now, SUCCESSFUL after the processing time. Montonio's limits: a
     * refundable method, at least 0.05, at most what is left to refund, and one refund per idempotency key.
     *
     * @param array{order_uuid: string, amount: int, idempotency_key: string} $values from Validate::refund()
     * @return array<string, mixed> the refund
     */
    public function refund(array $values): array
    {
        $order = $this->store->order($values['order_uuid']);
        if ($order === null || $order['access_key'] !== $this->config->accessKey) {
            throw new ApiError(404, "Order [{$values['order_uuid']}] not found");
        }
        $uuid = (string)$order['uuid'];
        if ($this->store->refundByKey($uuid, $values['idempotency_key']) !== null) {
            throw new ApiError(400, "Order uuid [{$uuid}] already has a refund with same idempotency key");
        }
        if (!in_array($order['status'], ['PAID', 'PARTIALLY_REFUNDED'], true)) {
            throw new ApiError(400, "Order [{$uuid}] is {$order['status']} and cannot be refunded");
        }
        if (!$this->refundable($order)) {
            throw new ApiError(400, 'Refunds of this payment method are not enabled for this store');
        }
        if ($values['amount'] < 5) {
            throw new ApiError(400, 'amount is under the min allowed amount: 0.05' . $order['currency']);
        }
        $available = $this->availableForRefund($order);
        if ($values['amount'] > $available) {
            throw new ApiError(400, 'Refund amount [' . Money::plain($values['amount']) . '] exceeds the total amount refundable [' . Money::plain($available) . ']');
        }
        $now = $this->clock->now();
        $refund = Ids::uuid();
        $this->store->insert('refunds', [
            'uuid' => $refund,
            'order_uuid' => $uuid,
            'amount' => $values['amount'],
            'status' => 'PENDING',
            'type' => $values['amount'] === (int)$order['grand_total'] ? 'FULL_REFUND' : 'PARTIAL_REFUND',
            'idempotency_key' => $values['idempotency_key'],
            'next_at' => Time::iso($now->modify('+' . $this->config->processingSeconds . ' seconds')),
            'created_at' => Time::iso($now),
            'updated_at' => Time::iso($now),
        ]);

        return (array)$this->store->refund($refund);
    }

    /**
     * Puts an order in any status (the test control API), with its webhook unless told not to.
     *
     * @param array<string, mixed> $order
     * @param string $status one of STATUSES
     * @param bool $webhook
     * @return array{order: array<string, mixed>, webhook: int|null}
     */
    public function force(array $order, string $status, bool $webhook): array
    {
        if (!in_array($status, self::STATUSES, true)) {
            throw new \InvalidArgumentException("Gateway::force: unknown status {$status}");
        }
        $now = Time::iso($this->clock->now());
        $changes = ['status' => $status, 'next_status' => null, 'next_at' => null, 'updated_at' => $now];
        if (in_array($status, self::PAID, true) && $order['paid_at'] === null) {
            $changes['paid_at'] = $now;
        }
        // A bank payment put in a paid status names a bank, as a paid one always does: the first one for its currency
        if ($order['method'] === 'paymentInitiation' && $order['provider_code'] === null && in_array($status, [...self::PAID, 'VOIDED'], true)) {
            foreach ($this->methods->banksFor((string)$order['currency']) as $country => $banks) {
                $changes['provider_code'] = array_key_first($banks);
                $changes['provider_country'] = $country;
                break;
            }
        }
        $this->store->update('orders', (string)$order['uuid'], $changes);

        return ['order' => (array)$this->store->order((string)$order['uuid']), 'webhook' => $webhook ? $this->queueOrder((string)$order['uuid'], true) : null];
    }

    /**
     * Puts a refund in any status (the test control API), with its webhook unless told not to. The order's status
     * follows its successful refunds.
     *
     * @param array<string, mixed> $refund
     * @param string $status one of REFUND_STATUSES
     * @param string|null $description Montonio's refundStatusDescription (INSUFFICIENT_FUNDS, DECLINED and so on)
     * @param bool $webhook
     * @return array{refund: array<string, mixed>, webhooks: list<int>}
     */
    public function forceRefund(array $refund, string $status, ?string $description, bool $webhook): array
    {
        if (!in_array($status, self::REFUND_STATUSES, true)) {
            throw new \InvalidArgumentException("Gateway::forceRefund: unknown status {$status}");
        }
        $this->store->update('refunds', (string)$refund['uuid'], ['status' => $status, 'description' => $description, 'next_at' => null, 'updated_at' => Time::iso($this->clock->now())]);

        return ['refund' => (array)$this->store->refund((string)$refund['uuid']), 'webhooks' => $this->refundChanged((string)$refund['uuid'], true, $webhook)];
    }

    /**
     * Sends the order's webhook again now, with its current status, as Montonio may send one more than once.
     *
     * @param array<string, mixed> $order
     * @return int|null the webhook, null when the order has no notificationUrl
     */
    public function resend(array $order): ?int
    {
        return $this->queueOrder((string)$order['uuid'], true);
    }

    /**
     * Creates a payment link.
     *
     * @param array<string, mixed> $values from Validate::link()
     * @param string $baseUrl
     * @param array<string, mixed> $request the token's payload as received
     * @return array<string, mixed> the link
     */
    public function createLink(array $values, string $baseUrl, array $request): array
    {
        $uuid = Ids::uuid();
        $this->store->insert('links', [
            'uuid' => $uuid,
            'short_id' => Ids::short(),
            'access_key' => $this->config->accessKey,
            'description' => $values['description'],
            'amount' => $values['amount'],
            'currency' => $values['currency'],
            'locale' => $values['locale'],
            'type' => $values['type'],
            'ask_info' => $values['ask_info'] ? 1 : 0,
            'expires_at' => $values['expires_at'],
            'notification_url' => $values['notification_url'],
            'return_url' => $values['return_url'],
            'merchant_reference' => $values['merchant_reference'],
            'payment_reference' => $values['payment_reference'],
            'preferred_provider' => $values['preferred_provider'],
            'preferred_country' => $values['preferred_country'],
            'base_url' => rtrim($baseUrl, '/'),
            'request' => json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => Time::iso($this->clock->now()),
        ]);

        return (array)$this->store->link($uuid);
    }

    /**
     * Why a payment link takes no payment now (expired, or a one-time link that is paid), null when it does.
     *
     * @param array<string, mixed> $link
     * @return string|null
     */
    public function linkClosed(array $link): ?string
    {
        if ((string)$link['expires_at'] <= Time::iso($this->clock->now())) {
            return 'This payment link has expired.';
        }
        if ($link['type'] === 'one_time') {
            foreach ($this->store->orders(null, null, (string)$link['uuid'], 100) as $order) {
                if (in_array($order['status'], self::PAID, true)) {
                    return 'This payment link has been paid.';
                }
            }
        }

        return null;
    }

    /**
     * The order a payment link makes when the customer pays through it: the link's amount and description, the
     * customer's details when the link asked for them, and the method the customer chose.
     *
     * @param array<string, mixed> $link
     * @param string $method
     * @param array{firstName: string, lastName: string, email: string}|null $payer
     * @return array<string, mixed> the order
     */
    public function linkOrder(array $link, string $method, ?array $payer): array
    {
        $options = ['paymentDescription' => $link['description']];
        foreach (['preferredProvider' => 'preferred_provider', 'preferredCountry' => 'preferred_country', 'paymentReference' => 'payment_reference'] as $key => $column) {
            if ($link[$column] !== null) {
                $options[$key] = $link[$column];
            }
        }
        $billing = $payer !== null ? array_merge(array_fill_keys(['firstName', 'lastName', 'email', 'phoneNumber', 'phoneCountry', 'addressLine1', 'addressLine2', 'locality', 'region', 'country', 'postalCode', 'companyName', 'companyLegalName', 'companyRegCode', 'companyVatNumber'], null), $payer) : null;

        return $this->createOrder([
            'merchant_reference' => $link['merchant_reference'] ?? 'link-' . $link['short_id'] . '-' . bin2hex(random_bytes(3)),
            'return_url' => $link['return_url'],
            'notification_url' => $link['notification_url'],
            'grand_total' => (int)$link['amount'],
            'currency' => $link['currency'],
            'locale' => $link['locale'],
            'method' => $method,
            'method_display' => null,
            'method_options' => $options,
            'provider_code' => $method === 'paymentInitiation' ? $link['preferred_provider'] : null,
            'provider_country' => $method === 'paymentInitiation' ? $link['preferred_country'] : null,
            'expires_in' => Validate::EXPIRES_DEFAULT,
            'billing' => $billing,
            'shipping' => null,
            'line_items' => null,
        ], (string)$link['base_url'], ['paymentLink' => $link['uuid']], (string)$link['uuid']);
    }

    /**
     * An order as GET /orders/{uuid} and POST /orders answer it.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function present(array $order): array
    {
        $options = json_decode((string)$order['method_options'], true);
        $options = is_array($options) ? $options : [];
        unset($options['preferredProvider']);
        $refunds = array_map(static fn (array $refund): array => [
            'uuid' => $refund['uuid'],
            'amount' => Money::plain((int)$refund['amount']),
            'status' => $refund['status'],
            'currency' => $order['currency'],
            'createdAt' => $refund['created_at'],
            'type' => $refund['type'],
        ], $this->store->refunds((string)$order['uuid']));
        $intent = match ($order['status']) {
            'PARTIALLY_REFUNDED', 'REFUNDED' => 'PAID',
            default => $order['status'],
        };

        return [
            'uuid' => $order['uuid'],
            'paymentStatus' => $order['status'],
            'locale' => $order['locale'],
            'merchantReference' => $order['merchant_reference'],
            'merchantReferenceDisplay' => $order['merchant_reference'],
            'merchantReturnUrl' => $order['return_url'],
            'merchantNotificationUrl' => $order['notification_url'],
            'grandTotal' => Money::text((int)$order['grand_total']),
            'currency' => $order['currency'],
            'paymentMethodType' => $order['method'],
            'storeUuid' => $this->config->storeUuid(),
            'paymentIntents' => [[
                'uuid' => $order['intent_uuid'],
                'paymentMethodType' => $order['method'],
                'paymentMethodMetadata' => (object)$options,
                'amount' => Money::text((int)$order['grand_total']),
                'currency' => $order['currency'],
                'status' => $intent,
                'serviceFee' => null,
                'serviceFeeCurrency' => $order['currency'],
                'createdAt' => $order['updated_at'],
            ]],
            'refunds' => $refunds,
            'availableForRefund' => Money::amount($this->availableForRefund($order)),
            'isRefundableType' => $this->refundable($order),
            'lineItems' => self::json($order['line_items']) ?? [],
            'billingAddress' => self::json($order['billing']),
            'shippingAddress' => self::json($order['shipping']),
            'expiresAt' => $order['expires_at'],
            'createdAt' => $order['created_at'],
            'storeName' => $this->config->storeName,
            'businessName' => $this->config->businessName,
            'paymentUrl' => $order['status'] === 'PENDING' ? $this->paymentUrl($order) : null,
        ];
    }

    /**
     * The order token's contents as Montonio sends them on the return address and in the webhook, without iat and
     * exp. The sender's IBAN and name come with a paid bank payment; Montonio still sends the snake_case fields it
     * means to remove.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function tokenPayload(array $order): array
    {
        $paid = in_array($order['status'], self::PAID, true) || $order['status'] === 'VOIDED';
        $bank = $order['method'] === 'paymentInitiation' && is_string($order['provider_code']) ? $this->methods->bankName($order['provider_code'], $order['provider_country']) : null;
        $billing = self::json($order['billing']);
        $name = trim(($billing['firstName'] ?? '') . ' ' . ($billing['lastName'] ?? ''));
        $payload = [
            'uuid' => $order['uuid'],
            'accessKey' => $this->config->accessKey,
            'merchantReference' => $order['merchant_reference'],
            'merchantReferenceDisplay' => $order['merchant_reference'],
            'paymentStatus' => $order['status'],
            'paymentMethod' => $order['method'],
            'grandTotal' => Money::amount((int)$order['grand_total']),
            'currency' => $order['currency'],
            'senderIban' => $paid && $bank !== null ? ($order['provider_country'] ?? 'EE') . '000000000000000000' : null,
            'senderName' => $paid && $bank !== null ? ($name !== '' ? $name : 'Test Customer') : null,
            'paymentProviderName' => $bank,
        ];
        if ($order['payment_link_uuid'] !== null) {
            $payload['paymentLinkUuid'] = $order['payment_link_uuid'];
        }

        return $payload + [
            'merchant_reference' => $order['merchant_reference'],
            'merchant_reference_display' => $order['merchant_reference'],
            'payment_status' => $order['status'],
        ];
    }

    /**
     * Where the customer goes back to: the order's returnUrl with a fresh order-token, as Montonio sends them back; an
     * order of a payment link without a returnUrl goes to its own page, as Montonio's thank-you page.
     *
     * @param array<string, mixed> $order
     * @return string
     */
    public function returnUrl(array $order): string
    {
        if (!is_string($order['return_url']) || $order['return_url'] === '') {
            return $this->paymentUrl($order);
        }
        $now = $this->clock->now()->getTimestamp();
        $token = Jwt::sign($this->tokenPayload($order) + ['iat' => $now, 'exp' => $now + self::RETURN_TOKEN_SECONDS], $this->config->secretKey);

        return Url::withQuery($order['return_url'], ['order-token' => $token]);
    }

    /**
     * The order's payment page, where the shop sends the customer (paymentUrl).
     *
     * @param array<string, mixed> $order
     * @return string
     */
    public function paymentUrl(array $order): string
    {
        return $order['base_url'] . '/' . $order['uuid'];
    }

    /**
     * What is left to refund of a paid order: the paid amount less the refunds that are not rejected or canceled.
     *
     * @param array<string, mixed> $order
     * @return int cents
     */
    public function availableForRefund(array $order): int
    {
        if (!in_array($order['status'], ['PAID', 'PARTIALLY_REFUNDED'], true)) {
            return 0;
        }
        $left = (int)$order['grand_total'];
        foreach ($this->store->refunds((string)$order['uuid']) as $refund) {
            if (!in_array($refund['status'], ['REJECTED', 'CANCELED'], true)) {
                $left -= (int)$refund['amount'];
            }
        }

        return max(0, $left);
    }

    /**
     * Whether the order's method can be refunded: every method but a bank payment, which needs bank refunds switched
     * on (FAKE_MONTONIO_BANK_REFUNDS) and EUR, as at Montonio.
     *
     * @param array<string, mixed> $order
     * @return bool
     */
    public function refundable(array $order): bool
    {
        return $order['method'] !== 'paymentInitiation' || ($this->config->bankRefunds && $order['currency'] === 'EUR');
    }

    /**
     * The country of the bank the customer chose: the order's preferred country when the bank is there, else the
     * first of the store's countries that has it for the order's currency.
     *
     * @param array<string, mixed> $order
     * @param string $bank
     * @return string|null
     */
    public function bankCountry(array $order, string $bank): ?string
    {
        $banks = $this->methods->banksFor((string)$order['currency']);
        $preferred = json_decode((string)$order['method_options'], true)['preferredCountry'] ?? null;
        if (is_string($preferred) && isset($banks[strtoupper($preferred)][$bank])) {
            return strtoupper($preferred);
        }
        foreach ($banks as $country => $list) {
            if (isset($list[$bank])) {
                return $country;
            }
        }

        return null;
    }

    /**
     * After a refund's status changed: the order's status follows its successful refunds (PARTIALLY_REFUNDED, REFUNDED,
     * or back to PAID), and the refund's webhook goes out, then the order's when its status changed.
     *
     * @param string $uuid the refund's
     * @param bool $claim the caller delivers the webhooks now, instead of the worker
     * @param bool $send whether to send the webhooks at all
     * @return list<int> the webhooks queued
     */
    private function refundChanged(string $uuid, bool $claim, bool $send): array
    {
        $refund = (array)$this->store->refund($uuid);
        $order = (array)$this->store->order((string)$refund['order_uuid']);
        $queued = [];
        if ($send) {
            $queued[] = $this->webhooks->queue('refund', $order, [
                'refundUuid' => $refund['uuid'],
                'refundStatus' => $refund['status'],
                'refundStatusDescription' => $refund['description'],
                'accessKey' => $this->config->accessKey,
                'refundAmount' => Money::amount((int)$refund['amount']),
                'orderUuid' => $order['uuid'],
            ], (string)$refund['uuid'], $claim);
        }
        if (!in_array($order['status'], ['PAID', 'PARTIALLY_REFUNDED', 'REFUNDED'], true)) {
            return self::ids($queued);
        }
        $refunded = 0;
        foreach ($this->store->refunds((string)$order['uuid']) as $row) {
            if ($row['status'] === 'SUCCESSFUL') {
                $refunded += (int)$row['amount'];
            }
        }
        $status = $refunded >= (int)$order['grand_total'] ? 'REFUNDED' : ($refunded > 0 ? 'PARTIALLY_REFUNDED' : 'PAID');
        if ($status !== $order['status']) {
            $this->store->update('orders', (string)$order['uuid'], ['status' => $status, 'updated_at' => Time::iso($this->clock->now())]);
            if ($send) {
                $queued[] = $this->queueOrder((string)$order['uuid'], $claim);
            }
        }

        return self::ids($queued);
    }

    /**
     * The webhooks that were queued; an order without a notificationUrl queues none.
     *
     * @param list<int|null> $queued
     * @return list<int>
     */
    private static function ids(array $queued): array
    {
        return array_values(array_filter($queued, static fn (?int $id): bool => $id !== null));
    }

    /**
     * Queues the order's webhook with its current status.
     *
     * @param string $uuid
     * @param bool $claim
     * @return int|null
     */
    private function queueOrder(string $uuid, bool $claim): ?int
    {
        $order = (array)$this->store->order($uuid);

        return $this->webhooks->queue('order', $order, $this->tokenPayload($order), null, $claim);
    }

    /**
     * A stored JSON column, null when empty.
     *
     * @param mixed $value
     * @return array<string|int, mixed>|null
     */
    private static function json(mixed $value): ?array
    {
        $data = is_string($value) ? json_decode($value, true) : null;

        return is_array($data) ? $data : null;
    }
}
