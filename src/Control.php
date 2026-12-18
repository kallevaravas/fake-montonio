<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The test control API under /_fake, which Montonio does not have: find orders, put an order or a refund in any
 * status, send a webhook again, run the worker's round now, forget everything. Answers are JSON; errors are
 * {"error": "..."}.
 */
final class Control
{
    /**
     * @param Gateway $gateway
     * @param Store $store
     * @param Webhooks $webhooks
     */
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Store $store,
        private readonly Webhooks $webhooks,
    ) {
    }

    /**
     * Answers a request to the control API.
     *
     * @param Request $request
     * @param string $path the path after /_fake
     * @return Response
     */
    public function handle(Request $request, string $path): Response
    {
        $method = $request->method;
        if ($method === 'GET' && $path === '/health') {
            return Response::json(['ok' => true, 'version' => App::VERSION]);
        }
        if ($method === 'GET' && $path === '/orders') {
            $reference = $request->query['merchantReference'] ?? null;
            $status = $request->query['status'] ?? null;
            $orders = $this->store->orders(is_string($reference) ? $reference : null, is_string($status) ? $status : null, null, self::limit($request));

            return Response::json(['orders' => array_map(fn (array $order): array => $this->view($order), $orders)]);
        }
        if (preg_match('~^/orders/([0-9a-f-]{36})(/status|/webhook)?$~', $path, $match) === 1) {
            $order = $this->store->order($match[1]);
            if ($order === null) {
                return self::fail(404, 'No order ' . $match[1]);
            }
            $action = $match[2] ?? '';
            if ($method === 'GET' && $action === '') {
                return Response::json(['order' => $this->view($order)]);
            }
            if ($method === 'POST' && $action === '/status') {
                return $this->status($request, $order);
            }
            if ($method === 'POST' && $action === '/webhook') {
                $id = $this->gateway->resend($order);

                return $id !== null
                    ? Response::json(['webhook' => Webhooks::view($this->webhooks->deliver($id))])
                    : self::fail(409, 'The order has no notificationUrl');
            }
        }
        if ($method === 'POST' && preg_match('~^/refunds/([0-9a-f-]{36})/status$~', $path, $match) === 1) {
            $refund = $this->store->refund($match[1]);

            return $refund !== null ? $this->refundStatus($request, $refund) : self::fail(404, 'No refund ' . $match[1]);
        }
        if ($method === 'GET' && $path === '/webhooks') {
            $order = $request->query['order_uuid'] ?? null;

            return Response::json(['webhooks' => array_map([Webhooks::class, 'view'], $this->store->webhooks(is_string($order) ? $order : null, self::limit($request)))]);
        }
        if ($method === 'GET' && $path === '/links') {
            return Response::json(['links' => $this->store->links(self::limit($request))]);
        }
        if ($method === 'POST' && $path === '/tick') {
            return Response::json(['advanced' => $this->gateway->advance(), 'delivered' => $this->webhooks->deliverDue()]);
        }
        if ($method === 'POST' && $path === '/reset') {
            $this->store->reset();

            return Response::json(['ok' => true]);
        }

        return self::fail(404, "Not found: {$method} /_fake{$path}");
    }

    /**
     * POST /_fake/orders/{uuid}/status {"status", "webhook"}: puts the order in a status and sends its webhook now
     * (unless "webhook" is false).
     *
     * @param Request $request
     * @param array<string, mixed> $order
     * @return Response
     */
    private function status(Request $request, array $order): Response
    {
        $input = $request->input();
        $status = $input['status'] ?? null;
        if (!is_string($status) || !in_array($status, Gateway::STATUSES, true)) {
            return self::fail(400, 'status must be one of ' . implode(', ', Gateway::STATUSES));
        }
        $result = $this->gateway->force($order, $status, self::send($input));

        return Response::json([
            'order' => $this->view($result['order']),
            'webhook' => $result['webhook'] !== null ? Webhooks::view($this->webhooks->deliver($result['webhook'])) : null,
        ]);
    }

    /**
     * POST /_fake/refunds/{uuid}/status {"status", "description", "webhook"}: puts a refund in a status and sends its
     * webhooks now (unless "webhook" is false).
     *
     * @param Request $request
     * @param array<string, mixed> $refund
     * @return Response
     */
    private function refundStatus(Request $request, array $refund): Response
    {
        $input = $request->input();
        $status = $input['status'] ?? null;
        if (!is_string($status) || !in_array($status, Gateway::REFUND_STATUSES, true)) {
            return self::fail(400, 'status must be one of ' . implode(', ', Gateway::REFUND_STATUSES));
        }
        $description = $input['description'] ?? null;
        $result = $this->gateway->forceRefund($refund, $status, is_string($description) && $description !== '' ? $description : null, self::send($input));
        $sent = array_map(fn (int $id): array => Webhooks::view($this->webhooks->deliver($id)), $result['webhooks']);

        return Response::json(['refund' => $result['refund'], 'order' => $this->view((array)$this->store->order((string)$result['refund']['order_uuid'])), 'webhooks' => $sent]);
    }

    /**
     * An order as GET /api/orders/{uuid} answers it, with what only the fake knows under "fake".
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function view(array $order): array
    {
        return $this->gateway->present($order) + ['fake' => [
            'providerCode' => $order['provider_code'],
            'providerCountry' => $order['provider_country'],
            'paymentLinkUuid' => $order['payment_link_uuid'],
            'nextStatus' => $order['next_status'],
            'nextAt' => $order['next_at'],
            'token' => $this->gateway->tokenPayload($order),
            'request' => json_decode((string)$order['request'], true),
            'webhooks' => array_map([Webhooks::class, 'view'], $this->store->webhooks((string)$order['uuid'], 100)),
        ]];
    }

    /**
     * Whether the request asks for webhooks: yes unless "webhook" is false.
     *
     * @param array<string, mixed> $input
     * @return bool
     */
    private static function send(array $input): bool
    {
        return !in_array($input['webhook'] ?? true, [false, 'false', '0', 0], true);
    }

    /**
     * The list's length from ?limit=, 50 by default, at most 500.
     *
     * @param Request $request
     * @return int
     */
    private static function limit(Request $request): int
    {
        $limit = $request->query['limit'] ?? 50;

        return is_numeric($limit) ? max(1, min(500, (int)$limit)) : 50;
    }

    /**
     * A refused control request.
     *
     * @param int $status
     * @param string $message
     * @return Response
     */
    private static function fail(int $status, string $message): Response
    {
        return Response::json(['error' => $message], $status);
    }
}
