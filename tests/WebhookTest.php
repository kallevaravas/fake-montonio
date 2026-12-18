<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

/**
 * The webhooks: what counts as delivered, the retries, and async mode.
 */
final class WebhookTest extends TestCase
{
    public function testA201CountsAsDelivered(): void
    {
        $this->sender->status = 201;
        $this->payByBank($this->createOrder());

        self::assertSame('sent', $this->request('GET', '/_fake/webhooks')->data()['webhooks'][0]['status']);
    }

    public function testIsTriedAgainUntilTheTriesAreUsedUp(): void
    {
        $this->boot(['webhookRetries' => [5, 30]]);
        $this->sender->status = 500;
        $this->payByBank($this->createOrder());
        $webhook = $this->request('GET', '/_fake/webhooks')->data()['webhooks'][0];
        self::assertSame('pending', $webhook['status']);
        self::assertSame(500, $webhook['last_status']);
        self::assertSame('2026-12-18T10:00:05.000Z', $webhook['next_attempt_at']);

        $this->clock->advance(5);
        $this->app->tick();
        $this->clock->advance(30);
        $this->app->tick();
        $webhook = $this->request('GET', '/_fake/webhooks')->data()['webhooks'][0];

        self::assertSame('failed', $webhook['status']);
        self::assertSame(3, $webhook['attempts']);
        self::assertCount(3, $this->sender->calls);
    }

    public function testARetrySignsAFreshToken(): void
    {
        $this->sender->status = 0;
        $this->payByBank($this->createOrder());
        self::assertSame('Connection refused', $this->request('GET', '/_fake/webhooks')->data()['webhooks'][0]['last_error']);

        $this->sender->status = 200;
        $this->clock->advance(5);
        $this->app->tick();

        self::assertSame($this->clock->now()->getTimestamp(), $this->sender->lastToken()['iat']);
        self::assertSame('sent', $this->request('GET', '/_fake/webhooks')->data()['webhooks'][0]['status']);
    }

    public function testAsyncModeLeavesTheWebhookToTheWorker(): void
    {
        $this->boot(['webhookMode' => 'async']);
        $this->payByBank($this->createOrder());
        self::assertCount(0, $this->sender->calls);

        $this->app->tick();
        self::assertCount(1, $this->sender->calls);
    }
}
