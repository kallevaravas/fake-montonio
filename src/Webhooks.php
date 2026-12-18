<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The webhooks to the shop, as Montonio sends them: a POST to the order's notificationUrl with {"orderToken": "..."}
 * when an order's paymentStatus changes, or {"refundToken": "..."} when a refund's status changes. The token is signed
 * with the store's secret key at each try. A webhook without a 200 or 201 answer is tried again after each of
 * FAKE_MONTONIO_WEBHOOK_RETRY_SECONDS, then marked failed (Montonio retries 13 times over 48 hours).
 */
final class Webhooks
{
    /** How long a token stays valid: an order token 4 hours, a refund token 7 days (Montonio's examples) */
    private const VALID = ['order' => 4 * 3600, 'refund' => 7 * 86400];

    /**
     * @param Store $store
     * @param Sender $sender
     * @param Clock $clock
     * @param Config $config
     */
    public function __construct(
        private readonly Store $store,
        private readonly Sender $sender,
        private readonly Clock $clock,
        private readonly Config $config,
    ) {
    }

    /**
     * Queues a webhook; null when the order has no notificationUrl. A claimed webhook is kept for the caller to
     * deliver() right away (the payment page in sync mode); the others go out with the worker.
     *
     * @param string $kind order or refund
     * @param array<string, mixed> $order
     * @param array<string, mixed> $payload the token's contents, without iat and exp
     * @param string|null $refund the refund's UUID
     * @param bool $claim
     * @return int|null the webhook's id
     */
    public function queue(string $kind, array $order, array $payload, ?string $refund, bool $claim): ?int
    {
        $url = (string)($order['notification_url'] ?? '');
        if ($url === '') {
            return null;
        }
        $now = Time::iso($this->clock->now());

        return $this->store->insert('webhooks', [
            'order_uuid' => $order['uuid'],
            'refund_uuid' => $refund,
            'kind' => $kind,
            'event' => (string)($kind === 'order' ? $payload['paymentStatus'] : $payload['refundStatus']),
            'url' => $url,
            'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => $claim ? 'sending' : 'pending',
            'attempts' => 0,
            'next_attempt_at' => $claim ? null : $now,
            'created_at' => $now,
        ]);
    }

    /**
     * One try of a webhook now: sent on a 200 or 201 answer, otherwise waiting for its next try, or failed when the
     * tries are used up.
     *
     * @param int $id
     * @return array<string, mixed> the webhook after the try
     */
    public function deliver(int $id): array
    {
        $webhook = $this->store->webhook($id);
        if ($webhook === null) {
            throw new \RuntimeException("Webhooks::deliver: no webhook {$id}");
        }
        $result = $this->sender->post((string)$webhook['url'], [$webhook['kind'] . 'Token' => $this->token($webhook)], $this->config->webhookTimeout, $this->config->webhookVerifyTls);
        $attempts = (int)$webhook['attempts'] + 1;
        $now = $this->clock->now();
        $retry = $this->config->webhookRetries[$attempts - 1] ?? null;
        $changes = [
            'attempts' => $attempts,
            'last_status' => $result['status'] > 0 ? $result['status'] : null,
            'last_error' => $result['error'] !== '' ? $result['error'] : null,
        ];
        if (in_array($result['status'], [200, 201], true)) {
            $changes += ['status' => 'sent', 'sent_at' => Time::iso($now), 'next_attempt_at' => null];
        } elseif ($retry !== null) {
            $changes += ['status' => 'pending', 'next_attempt_at' => Time::iso($now->modify('+' . max(0, $retry) . ' seconds'))];
        } else {
            $changes += ['status' => 'failed', 'next_attempt_at' => null];
        }
        $this->store->update('webhooks', $id, $changes);

        return (array)$this->store->webhook($id);
    }

    /**
     * Sends every webhook whose try is due (new ones in async mode, and retries).
     *
     * @return int how many were tried
     */
    public function deliverDue(): int
    {
        $count = 0;
        foreach ($this->store->dueWebhooks(Time::iso($this->clock->now())) as $webhook) {
            if ($this->store->claimWebhook((int)$webhook['id'])) {
                $this->deliver((int)$webhook['id']);
                $count++;
            }
        }

        return $count;
    }

    /**
     * A webhook as the dashboard and the control API show it: its token's contents instead of the stored payload.
     *
     * @param array<string, mixed> $webhook
     * @return array<string, mixed>
     */
    public static function view(array $webhook): array
    {
        $payload = json_decode((string)$webhook['payload'], true);
        unset($webhook['payload']);

        return $webhook + ['token' => is_array($payload) ? $payload : []];
    }

    /**
     * The webhook's token, signed now with a fresh iat and exp.
     *
     * @param array<string, mixed> $webhook
     * @return string
     */
    private function token(array $webhook): string
    {
        $payload = json_decode((string)$webhook['payload'], true);
        $now = $this->clock->now()->getTimestamp();

        return Jwt::sign((is_array($payload) ? $payload : []) + ['iat' => $now, 'exp' => $now + self::VALID[$webhook['kind']]], $this->config->secretKey);
    }
}
