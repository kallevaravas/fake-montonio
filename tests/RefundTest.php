<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

/**
 * Refunds: Montonio's limits, the refund's own webhook and the order's status after it.
 */
final class RefundTest extends TestCase
{
    /**
     * A paid order of 12.50.
     *
     * @return array<string, mixed>
     */
    private function paidOrder(): array
    {
        $order = $this->createOrder();
        $this->payByBank($order);

        return $order;
    }

    public function testAPartialRefundIsPendingThenSuccessful(): void
    {
        $order = $this->paidOrder();
        $response = $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 5, 'idempotencyKey' => 'r-1']);
        self::assertSame(201, $response->status, $response->body);
        $refund = $response->data();
        self::assertSame(['uuid', 'amount', 'status', 'currency', 'createdAt', 'type'], array_keys($refund));
        self::assertSame(5, $refund['amount']);
        self::assertSame('PENDING', $refund['status']);
        self::assertSame('PARTIAL_REFUND', $refund['type']);
        self::assertSame(7.5, $this->order((string)$order['uuid'])['availableForRefund']);

        $this->clock->advance(10);
        $this->app->tick();
        $status = $this->order((string)$order['uuid']);
        self::assertSame('PARTIALLY_REFUNDED', $status['paymentStatus']);
        self::assertSame([['uuid' => $refund['uuid'], 'amount' => '5', 'status' => 'SUCCESSFUL', 'currency' => 'EUR', 'createdAt' => '2026-12-18T10:00:00.000Z', 'type' => 'PARTIAL_REFUND']], $status['refunds']);

        $token = $this->sender->lastToken('refund');
        self::assertSame(['refundUuid', 'refundStatus', 'refundStatusDescription', 'accessKey', 'refundAmount', 'orderUuid', 'iat', 'exp'], array_keys($token));
        self::assertSame('SUCCESSFUL', $token['refundStatus']);
        self::assertSame(5, $token['refundAmount']);
        self::assertSame(7 * 86400, $token['exp'] - $token['iat']);
        self::assertSame('PARTIALLY_REFUNDED', $this->sender->lastToken()['paymentStatus']);
    }

    public function testRefundingTheRestMakesTheOrderRefunded(): void
    {
        $order = $this->paidOrder();
        $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 2.5, 'idempotencyKey' => 'r-1']);
        $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 10, 'idempotencyKey' => 'r-2']);
        $this->clock->advance(10);
        $this->app->tick();

        self::assertSame('REFUNDED', $this->order((string)$order['uuid'])['paymentStatus']);
        self::assertSame(0, $this->order((string)$order['uuid'])['availableForRefund']);
    }

    public function testMontonioLimits(): void
    {
        $order = $this->paidOrder();
        $refund = fn (mixed $amount, string $key): array => $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => $amount, 'idempotencyKey' => $key])->data();

        self::assertSame('amount is under the min allowed amount: 0.05EUR', $refund(0.04, 'a')['message']);
        self::assertSame('Refund amount [12.51] exceeds the total amount refundable [12.5]', $refund(12.51, 'b')['message']);
        $refund(1, 'c');
        self::assertSame("Order uuid [{$order['uuid']}] already has a refund with same idempotency key", $refund(1, 'c')['message']);
        self::assertContains('orderUuid must be a UUID', $this->apiPost('/refunds', ['orderUuid' => 'x', 'amount' => 1, 'idempotencyKey' => 'd'])->data()['message']);
    }

    public function testAnUnpaidOrderCannotBeRefunded(): void
    {
        $order = $this->createOrder();
        $response = $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 1, 'idempotencyKey' => 'a']);

        self::assertSame(400, $response->status);
        self::assertSame("Order [{$order['uuid']}] is PENDING and cannot be refunded", $response->data()['message']);
    }

    public function testBankRefundsCanBeSwitchedOff(): void
    {
        $this->boot(['bankRefunds' => false]);
        $order = $this->paidOrder();
        self::assertFalse($this->order((string)$order['uuid'])['isRefundableType']);

        $response = $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 1, 'idempotencyKey' => 'a']);
        self::assertSame(400, $response->status);
    }

    public function testARejectedRefundFreesItsAmountAgain(): void
    {
        $order = $this->paidOrder();
        $refund = $this->apiPost('/refunds', ['orderUuid' => $order['uuid'], 'amount' => 12.5, 'idempotencyKey' => 'a'])->data();
        $response = $this->request('POST', '/_fake/refunds/' . $refund['uuid'] . '/status', ['status' => 'REJECTED', 'description' => 'INSUFFICIENT_FUNDS']);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('INSUFFICIENT_FUNDS', $this->sender->lastToken('refund')['refundStatusDescription']);
        self::assertSame(12.5, $this->order((string)$order['uuid'])['availableForRefund']);
        self::assertSame('PAID', $this->order((string)$order['uuid'])['paymentStatus']);
    }
}
