<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Montonio's Stargate payments API under /api, as a shop calls it: the store's payment methods, orders, refunds and
 * payment links. A GET carries its token in "Authorization: Bearer"; a POST is {"data": "<token>"}, the token holding
 * the request itself. Every token carries the store's access key and is signed with its secret key (HS256).
 */
final class Api
{
    /** Montonio's endpoints the fake leaves out: answered 501, so a shop sees at once what the fake does not do */
    private const NOT_IMPLEMENTED = '~^/(sessions|payouts|store-balances)(/|$)~';

    /**
     * @param Gateway $gateway
     * @param Store $store
     * @param Config $config
     * @param Clock $clock
     */
    public function __construct(
        private readonly Gateway $gateway,
        private readonly Store $store,
        private readonly Config $config,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Answers a request to the API.
     *
     * @param Request $request
     * @param string $path the path after /api (/orders)
     * @return Response
     */
    public function handle(Request $request, string $path): Response
    {
        $method = $request->method;
        if ($method === 'GET' && $path === '/stores/payment-methods') {
            $this->verify($request->bearer());

            return Response::json($this->gateway->methods->catalogue($this->config->baseUrl($request)));
        }
        if ($method === 'GET' && preg_match('~^/orders/([0-9a-fA-F-]{36})$~', $path, $match) === 1) {
            $this->verify($request->bearer());

            return $this->order(strtolower($match[1]));
        }
        if ($method === 'POST' && $path === '/orders') {
            $data = $this->posted($request);
            $order = $this->gateway->createOrder(Validate::order($data, $this->config, $this->gateway->methods), $this->config->baseUrl($request), $data);

            return Response::json($this->gateway->present($order), 201);
        }
        if ($method === 'POST' && $path === '/refunds') {
            $this->gateway->advance();
            $refund = $this->gateway->refund(Validate::refund($this->posted($request)));
            $order = (array)$this->store->order((string)$refund['order_uuid']);

            return Response::json([
                'uuid' => $refund['uuid'],
                'amount' => Money::amount((int)$refund['amount']),
                'status' => $refund['status'],
                'currency' => $order['currency'],
                'createdAt' => $refund['created_at'],
                'type' => $refund['type'],
            ], 201);
        }
        if ($method === 'POST' && $path === '/payment-links') {
            $data = $this->posted($request);
            $link = $this->gateway->createLink(Validate::link($data, $this->gateway->methods, $this->clock->now()), $this->config->baseUrl($request), $data);

            return Response::json([
                'uuid' => $link['uuid'],
                'url' => $link['base_url'] . '/pl/' . $link['uuid'],
                'shortUrl' => $link['base_url'] . '/pl/' . $link['short_id'],
            ], 201);
        }
        if (preg_match(self::NOT_IMPLEMENTED, $path) === 1) {
            throw new ApiError(501, "fake-montonio does not implement {$method} /api{$path}");
        }

        throw new ApiError(404, "Cannot {$method} /api{$path}");
    }

    /**
     * GET /orders/{uuid}: the order with its payment and refunds. A later bank answer, an expiry or a refund that is
     * due is applied first, so the status is right even without the worker.
     *
     * @param string $uuid
     * @return Response
     */
    private function order(string $uuid): Response
    {
        $this->gateway->advance();
        $order = $this->store->order($uuid);
        if ($order === null || $order['access_key'] !== $this->config->accessKey) {
            throw new ApiError(404, "Order [{$uuid}] not found");
        }

        return Response::json($this->gateway->present($order));
    }

    /**
     * The checked token of a POST: the body is {"data": "<token>"}.
     *
     * @param Request $request
     * @return array<string, mixed> the token's payload
     */
    private function posted(Request $request): array
    {
        $body = $request->json();
        if ($body === null || !is_string($body['data'] ?? null)) {
            throw ApiError::invalid(['data must be a JWT string']);
        }

        return $this->verify($body['data']);
    }

    /**
     * A token checked against the store's keys.
     *
     * @param string $token
     * @return array<string, mixed> its payload
     */
    private function verify(string $token): array
    {
        return Jwt::verify($token, $this->config, $this->clock->now());
    }
}
