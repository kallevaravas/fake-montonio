<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

/**
 * The test control API under /_fake.
 */
final class ControlTest extends TestCase
{
    public function testHealth(): void
    {
        self::assertSame(['ok' => true, 'version' => \FakeMontonio\App::VERSION], $this->request('GET', '/_fake/health')->data());
    }

    public function testPutsAnOrderInAnyStatusWithItsWebhook(): void
    {
        $order = $this->createOrder(['merchantReference' => 'T-9']);
        $response = $this->request('POST', '/_fake/orders/' . $order['uuid'] . '/status', ['status' => 'PAID']);

        self::assertSame(200, $response->status, $response->body);
        self::assertSame('PAID', $response->data()['order']['paymentStatus']);
        self::assertSame('sent', $response->data()['webhook']['status']);
        self::assertSame('PAID', $response->data()['webhook']['token']['paymentStatus']);
        self::assertSame('Swedbank Eesti', $this->sender->lastToken()['paymentProviderName']);

        $quiet = $this->request('POST', '/_fake/orders/' . $order['uuid'] . '/status', ['status' => 'VOIDED', 'webhook' => false]);
        self::assertNull($quiet->data()['webhook']);
        self::assertCount(1, $this->sender->calls);
        self::assertSame(400, $this->request('POST', '/_fake/orders/' . $order['uuid'] . '/status', ['status' => 'LOST'])->status);
    }

    public function testFindsOrdersAndSendsAWebhookAgain(): void
    {
        $order = $this->createOrder(['merchantReference' => 'T-10']);
        $this->createOrder(['merchantReference' => 'T-11']);
        $found = $this->request('GET', '/_fake/orders?merchantReference=T-10')->data()['orders'];
        self::assertCount(1, $found);
        self::assertSame('PENDING', $found[0]['fake']['token']['paymentStatus']);

        $response = $this->request('POST', '/_fake/orders/' . $order['uuid'] . '/webhook');
        self::assertSame('PENDING', $response->data()['webhook']['token']['paymentStatus']);
        self::assertCount(1, $this->sender->calls);
        self::assertSame(404, $this->request('GET', '/_fake/orders/00000000-0000-4000-8000-000000000000')->status);
    }

    public function testTickAndReset(): void
    {
        $this->createOrder(['expiresIn' => 5]);
        $this->clock->advance(300);
        self::assertSame(['advanced' => 1, 'delivered' => 1], $this->request('POST', '/_fake/tick')->data());

        $this->request('POST', '/_fake/reset');
        self::assertSame([], $this->request('GET', '/_fake/orders')->data()['orders']);
        self::assertSame([], $this->request('GET', '/_fake/webhooks')->data()['webhooks']);
    }
}
