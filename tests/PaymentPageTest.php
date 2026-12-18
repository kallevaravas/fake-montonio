<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

use FakeMontonio\Jwt;

/**
 * The payment page as a customer uses it: the bank choice, the bank's buttons, cards, the way back to the shop with
 * the order token, and the webhook.
 */
final class PaymentPageTest extends TestCase
{
    public function testListsTheBanksOfTheCurrencyWithThePreferredCountryFirst(): void
    {
        $order = $this->createOrder([], ['methodOptions' => ['preferredCountry' => 'LT']]);
        $page = $this->request('GET', self::local((string)$order['paymentUrl']));

        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-provider="LHVBEE22"', $page->body);
        self::assertStringContainsString('data-provider="CBSBLT26"', $page->body);
        self::assertStringNotContainsString('data-provider="BPKOPLPW"', $page->body);
        self::assertStringNotContainsString('Banks in Poland', $page->body);
        self::assertLessThan(strpos($page->body, 'Banks in Estonia'), strpos($page->body, 'Banks in Lithuania'));
        self::assertStringContainsString('12.50 EUR', $page->body);
    }

    public function testAPreferredBankOpensItsPageAtOnce(): void
    {
        $order = $this->createOrder([], ['methodOptions' => ['preferredProvider' => 'HABAEE2X', 'preferredCountry' => 'EE']]);
        $page = $this->request('GET', self::local((string)$order['paymentUrl']));

        self::assertStringContainsString('<h1>Swedbank Eesti</h1>', $page->body);
        self::assertStringContainsString('data-outcome="pay"', $page->body);
        self::assertStringContainsString('Choose another bank', $page->body);
        self::assertStringContainsString('Banks in Estonia', $this->request('GET', self::local((string)$order['paymentUrl']) . '?choose=1')->body);
    }

    public function testBankPaymentIsPaidSendsTheWebhookAndReturnsTheCustomer(): void
    {
        $order = $this->createOrder(['merchantReference' => 'T-4150']);
        $response = $this->payByBank($order);

        self::assertSame(303, $response->status);
        self::assertStringStartsWith(self::RETURN . '?order-token=', $response->headers['Location']);
        $returned = self::returnToken($response->headers['Location']);
        self::assertSame('PAID', $returned['paymentStatus']);
        self::assertSame($order['uuid'], $returned['uuid']);

        self::assertCount(1, $this->sender->calls);
        self::assertSame(self::NOTIFY, $this->sender->calls[0]['url']);
        $token = (string)$this->sender->calls[0]['body']['orderToken'];
        $payload = Jwt::verify($token, new \FakeMontonio\Config(), $this->clock->now());
        self::assertSame([
            'uuid' => $order['uuid'],
            'accessKey' => self::ACCESS,
            'merchantReference' => 'T-4150',
            'merchantReferenceDisplay' => 'T-4150',
            'paymentStatus' => 'PAID',
            'paymentMethod' => 'paymentInitiation',
            'grandTotal' => 12.5,
            'currency' => 'EUR',
            'senderIban' => 'EE000000000000000000',
            'senderName' => 'Mari Maasikas',
            'paymentProviderName' => 'LHV',
            'merchant_reference' => 'T-4150',
            'merchant_reference_display' => 'T-4150',
            'payment_status' => 'PAID',
            'iat' => 1797588000,
            'exp' => 1797588000 + 4 * 3600,
        ], $payload);

        $status = $this->order((string)$order['uuid']);
        self::assertSame('PAID', $status['paymentStatus']);
        self::assertNull($status['paymentUrl']);
        self::assertSame(12.5, $status['availableForRefund']);
    }

    public function testKeepsTheReturnUrlsOwnQueryAndFragment(): void
    {
        $order = $this->createOrder(['returnUrl' => 'https://shop.example.com/return?lang=en#top']);
        $location = $this->payByBank($order)->headers['Location'];

        self::assertStringStartsWith('https://shop.example.com/return?lang=en&order-token=', $location);
        self::assertStringEndsWith('#top', $location);
    }

    public function testCancelLeavesTheOrderPendingWithoutAWebhook(): void
    {
        $order = $this->createOrder();
        $response = $this->request('POST', self::local((string)$order['paymentUrl']), null, ['outcome' => 'cancel']);

        self::assertSame('PENDING', self::returnToken($response->headers['Location'])['paymentStatus']);
        self::assertCount(0, $this->sender->calls);
        self::assertSame('PENDING', $this->order((string)$order['uuid'])['paymentStatus']);
    }

    public function testAnUnpaidOrderIsAbandonedWhenItsTimeIsUp(): void
    {
        $order = $this->createOrder(['expiresIn' => 5]);
        $this->clock->advance(5 * 60 - 1);
        $this->app->tick();
        self::assertSame('PENDING', $this->order((string)$order['uuid'])['paymentStatus']);

        $this->clock->advance(1);
        $this->app->tick();
        self::assertSame('ABANDONED', $this->order((string)$order['uuid'])['paymentStatus']);
        self::assertSame('ABANDONED', $this->sender->lastToken()['paymentStatus']);
        self::assertStringContainsString('data-status="ABANDONED"', $this->request('GET', self::local((string)$order['paymentUrl']))->body);
    }

    public function testAuthorizedNowPaidLater(): void
    {
        $order = $this->createOrder();
        $this->payByBank($order, 'authorize');
        self::assertSame('AUTHORIZED', $this->sender->lastToken()['paymentStatus']);

        $this->clock->advance(10);
        $this->app->tick();
        self::assertSame('PAID', $this->order((string)$order['uuid'])['paymentStatus']);
        self::assertSame(['AUTHORIZED', 'PAID'], array_map(static fn (array $call): string => (string)Jwt::payload((string)$call['body']['orderToken'])['paymentStatus'], $this->sender->calls));
    }

    public function testPaidNowVoidedLater(): void
    {
        $order = $this->createOrder();
        $this->payByBank($order, 'void_later');
        self::assertSame('PAID', $this->order((string)$order['uuid'])['paymentStatus']);

        $this->clock->advance(10);
        self::assertSame('VOIDED', $this->order((string)$order['uuid'])['paymentStatus']);
        $this->app->tick();
        self::assertSame('VOIDED', $this->sender->lastToken()['paymentStatus']);
    }

    public function testASecondClickChangesNothing(): void
    {
        $order = $this->createOrder();
        $this->payByBank($order);
        $again = $this->request('POST', self::local((string)$order['paymentUrl']), null, ['provider' => 'LHVBEE22', 'outcome' => 'void_later']);

        self::assertSame('PAID', self::returnToken($again->headers['Location'])['paymentStatus']);
        self::assertCount(1, $this->sender->calls);
        $this->clock->advance(60);
        self::assertSame('PAID', $this->order((string)$order['uuid'])['paymentStatus']);
    }

    public function testCardPaymentHasNoBankStep(): void
    {
        $order = $this->createOrder([], ['method' => 'cardPayments', 'methodOptions' => []]);
        $page = $this->request('GET', self::local((string)$order['paymentUrl']));
        self::assertStringContainsString('<h1>Card payment</h1>', $page->body);
        self::assertStringNotContainsString('data-outcome="authorize"', $page->body);

        $refused = $this->request('POST', self::local((string)$order['paymentUrl']), null, ['outcome' => 'authorize']);
        self::assertSame(400, $refused->status);

        $this->request('POST', self::local((string)$order['paymentUrl']), null, ['outcome' => 'pay']);
        $token = $this->sender->lastToken();
        self::assertSame('cardPayments', $token['paymentMethod']);
        self::assertNull($token['paymentProviderName']);
        self::assertNull($token['senderIban']);
    }

    public function testABankPaymentNeedsABankOfTheStore(): void
    {
        $order = $this->createOrder();

        self::assertSame(400, $this->request('POST', self::local((string)$order['paymentUrl']), null, ['outcome' => 'pay'])->status);
        self::assertSame(400, $this->request('POST', self::local((string)$order['paymentUrl']), null, ['outcome' => 'pay', 'provider' => 'BPKOPLPW'])->status);
        self::assertSame(404, $this->request('GET', self::local((string)$order['paymentUrl']) . '?provider=NOPE')->status);
    }

    public function testAPlnOrderOffersPolishBanksAndRevolut(): void
    {
        $order = $this->createOrder(['currency' => 'PLN'], ['currency' => 'PLN', 'methodOptions' => ['preferredCountry' => 'PL']]);
        $page = $this->request('GET', self::local((string)$order['paymentUrl']))->body;

        self::assertStringContainsString('data-provider="BPKOPLPW"', $page);
        self::assertStringContainsString('data-provider="RVUALT2V"', $page);
        self::assertStringNotContainsString('data-provider="LHVBEE22"', $page);
        self::assertStringNotContainsString('Banks in Estonia', $page);
    }

    public function testTheDashboardListsOrdersAndWebhooks(): void
    {
        $order = $this->createOrder(['merchantReference' => 'T-55']);
        $this->payByBank($order);
        $page = $this->request('GET', '/');

        self::assertSame(200, $page->status);
        self::assertStringContainsString('http://fake.test/api', $page->body);
        self::assertStringContainsString('T-55', $page->body);
        self::assertStringContainsString('data-status="sent"', $page->body);
        self::assertStringContainsString('fake-montonio-secret-key-0123456789', $page->body);

        $this->boot(['secretKey' => 'own-secret']);
        self::assertStringNotContainsString('own-secret', $this->request('GET', '/')->body);
    }
}
