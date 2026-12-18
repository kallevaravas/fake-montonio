<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

use FakeMontonio\App;
use FakeMontonio\Config;
use FakeMontonio\Jwt;
use FakeMontonio\Request;
use FakeMontonio\Response;
use FakeMontonio\Store;

/**
 * Runs the fake in the test's own process: an in-memory database, a clock that stands still and a sender that records
 * the webhooks. Requests are built directly and answered by App::handle().
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected const ACCESS = 'fake-montonio-access-key';
    protected const SECRET = 'fake-montonio-secret-key-0123456789';
    protected const NOTIFY = 'https://shop.example.com/montonio/notify';
    protected const RETURN = 'https://shop.example.com/return';

    protected App $app;
    protected FixedClock $clock;
    protected RecordingSender $sender;

    protected function setUp(): void
    {
        $this->boot();
    }

    /**
     * Starts the fake again with settings of the test's own over the defaults.
     *
     * @param array<string, mixed> $settings Config's named arguments
     * @return void
     */
    protected function boot(array $settings = []): void
    {
        $this->clock = new FixedClock();
        $this->sender = new RecordingSender();
        $this->app = new App(new Config(...$settings), Store::connect(':memory:'), $this->clock, $this->sender);
    }

    /**
     * A request to the fake, as the shop or the browser at http://fake.test sends it.
     *
     * @param string $method
     * @param string $path with or without a query
     * @param array<string, mixed>|null $json a JSON body
     * @param array<string, mixed> $form form fields
     * @param array<string, string> $headers
     * @return Response
     */
    protected function request(string $method, string $path, ?array $json = null, array $form = [], array $headers = []): Response
    {
        $parts = parse_url($path);
        parse_str($parts['query'] ?? '', $query);

        return $this->app->handle(new Request(
            $method,
            $parts['path'] ?? '/',
            $query,
            $form,
            $json !== null ? (string)json_encode($json) : '',
            ['host' => 'fake.test'] + $headers + ($json !== null ? ['content-type' => 'application/json'] : []),
        ));
    }

    /**
     * A token as a shop signs it: the access key and an exp 10 minutes ahead, over the payload.
     *
     * @param array<string, mixed> $payload
     * @param string $secret
     * @return string
     */
    protected function token(array $payload = [], string $secret = self::SECRET): string
    {
        return Jwt::sign($payload + ['accessKey' => self::ACCESS, 'exp' => $this->clock->now()->getTimestamp() + 600], $secret);
    }

    /**
     * A GET to the API with a Bearer token.
     *
     * @param string $path after /api
     * @return Response
     */
    protected function apiGet(string $path): Response
    {
        return $this->request('GET', '/api' . $path, null, [], ['authorization' => 'Bearer ' . $this->token()]);
    }

    /**
     * A POST to the API: {"data": "<token>"} with the payload in the token.
     *
     * @param string $path after /api
     * @param array<string, mixed> $payload
     * @return Response
     */
    protected function apiPost(string $path, array $payload): Response
    {
        return $this->request('POST', '/api' . $path, ['data' => $this->token($payload)]);
    }

    /**
     * The fields of an order of 12.50 EUR paid by bank, as a shop sends them.
     *
     * @param array<string, mixed> $fields over the defaults
     * @param array<string, mixed> $payment over the payment's defaults
     * @return array<string, mixed>
     */
    protected function orderFields(array $fields = [], array $payment = []): array
    {
        return $fields + [
            'merchantReference' => 'order-' . bin2hex(random_bytes(4)),
            'returnUrl' => self::RETURN,
            'notificationUrl' => self::NOTIFY,
            'grandTotal' => 12.5,
            'currency' => 'EUR',
            'locale' => 'et',
            'billingAddress' => ['firstName' => 'Mari', 'lastName' => 'Maasikas', 'email' => 'mari@example.com', 'country' => 'EE'],
            'lineItems' => [['name' => 'Course', 'quantity' => 1, 'finalPrice' => 12.5]],
            'payment' => $payment + ['method' => 'paymentInitiation', 'amount' => 12.5, 'currency' => 'EUR', 'methodOptions' => ['preferredCountry' => 'EE']],
        ];
    }

    /**
     * Creates an order and returns the answer's data.
     *
     * @param array<string, mixed> $fields over the defaults
     * @param array<string, mixed> $payment over the payment's defaults
     * @return array<string, mixed>
     */
    protected function createOrder(array $fields = [], array $payment = []): array
    {
        $response = $this->apiPost('/orders', $this->orderFields($fields, $payment));
        self::assertSame(201, $response->status, $response->body);

        return $response->data();
    }

    /**
     * The order as the API answers it.
     *
     * @param string $uuid
     * @return array<string, mixed>
     */
    protected function order(string $uuid): array
    {
        $response = $this->apiGet('/orders/' . $uuid);
        self::assertSame(200, $response->status, $response->body);

        return $response->data();
    }

    /**
     * The path of a link the fake gave out (http://fake.test/...).
     *
     * @param string $url
     * @return string
     */
    protected static function local(string $url): string
    {
        self::assertStringStartsWith('http://fake.test/', $url);

        return substr($url, strlen('http://fake.test'));
    }

    /**
     * Opens the bank's page and presses one of its buttons; returns the redirect.
     *
     * @param array<string, mixed> $order the order's answer
     * @param string $outcome
     * @param string $bank
     * @return Response
     */
    protected function payByBank(array $order, string $outcome = 'pay', string $bank = 'LHVBEE22'): Response
    {
        $page = $this->request('GET', self::local((string)$order['paymentUrl']) . '?provider=' . $bank);
        self::assertSame(200, $page->status, $page->body);

        return $this->request('POST', self::local((string)$order['paymentUrl']), null, ['provider' => $bank, 'outcome' => $outcome]);
    }

    /**
     * The order-token on a return address, read.
     *
     * @param string $location
     * @return array<string, mixed>
     */
    protected static function returnToken(string $location): array
    {
        parse_str((string)parse_url($location, PHP_URL_QUERY), $query);

        return Jwt::payload((string)($query['order-token'] ?? ''));
    }
}
