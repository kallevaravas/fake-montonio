<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

use FakeMontonio\Jwt;

/**
 * The API as a shop calls it: the tokens, the payment methods, orders and Montonio's errors.
 */
final class ApiTest extends TestCase
{
    public function testListsTheMethodsAndTheBanksPerCountry(): void
    {
        $response = $this->apiGet('/stores/payment-methods');
        self::assertSame(200, $response->status, $response->body);
        $data = $response->data();

        self::assertSame('fake-montonio store', $data['name']);
        $ee = $data['paymentMethods']['paymentInitiation']['setup']['EE'];
        self::assertSame(['EUR'], $ee['supportedCurrencies']);
        self::assertContains(['code' => 'LHVBEE22', 'name' => 'LHV', 'logoUrl' => 'http://fake.test/logos/LHVBEE22.png', 'supportedCurrencies' => ['EUR']], $ee['paymentMethods']);
        self::assertSame(['PLN'], $data['paymentMethods']['paymentInitiation']['setup']['PL']['supportedCurrencies']);
        self::assertSame('http://fake.test/logos/cardPayments.png', $data['paymentMethods']['cardPayments']['logoUrl']);
    }

    public function testNarrowsTheMethodsAndCountriesToTheSettings(): void
    {
        $this->boot(['methods' => ['paymentInitiation'], 'countries' => ['EE']]);
        $data = $this->apiGet('/stores/payment-methods')->data();

        self::assertSame(['paymentInitiation'], array_keys($data['paymentMethods']));
        self::assertSame(['EE'], array_keys($data['paymentMethods']['paymentInitiation']['setup']));
    }

    public function testRefusesTokensAsMontonioDoes(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $cases = [
            'no token' => ['', 401, 'Unauthorized'],
            'another store' => [Jwt::sign(['accessKey' => 'someone-else', 'exp' => $now + 600], self::SECRET), 401, 'STORE_NOT_FOUND'],
            'wrong secret' => [$this->token([], 'not-the-secret'), 403, 'INVALID_TOKEN'],
            'expired' => [Jwt::sign(['accessKey' => self::ACCESS, 'exp' => $now - 1], self::SECRET), 403, 'TOKEN_EXPIRED'],
            'no exp' => [Jwt::sign(['accessKey' => self::ACCESS], self::SECRET), 403, 'TOKEN_EXPIRED'],
            'junk' => ['a.b.c', 403, 'INVALID_TOKEN'],
        ];
        foreach ($cases as $name => [$token, $status, $message]) {
            $response = $this->request('GET', '/api/stores/payment-methods', null, [], $token !== '' ? ['authorization' => 'Bearer ' . $token] : []);
            self::assertSame($status, $response->status, $name);
            self::assertSame($message, $response->data()['message'], $name);
            self::assertSame($status, $response->data()['statusCode'], $name);
        }
    }

    public function testRefusesAnAlgNoneToken(): void
    {
        $head = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
        $body = rtrim(strtr(base64_encode((string)json_encode(['accessKey' => self::ACCESS, 'exp' => $this->clock->now()->getTimestamp() + 600])), '+/', '-_'), '=');
        $response = $this->request('GET', '/api/stores/payment-methods', null, [], ['authorization' => "Bearer {$head}.{$body}."]);

        self::assertSame(403, $response->status);
    }

    public function testCreatesAnOrderWithItsPaymentUrl(): void
    {
        $order = $this->createOrder(['merchantReference' => 'T-1001', 'expiresIn' => 60]);

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $order['uuid']);
        self::assertSame('PENDING', $order['paymentStatus']);
        self::assertSame('T-1001', $order['merchantReference']);
        self::assertSame('12.50', $order['grandTotal']);
        self::assertSame('paymentInitiation', $order['paymentMethodType']);
        self::assertSame('http://fake.test/' . $order['uuid'], $order['paymentUrl']);
        self::assertSame('2026-12-18T11:00:00.000Z', $order['expiresAt']);
        self::assertSame('Maasikas', $order['billingAddress']['lastName']);
        self::assertNull($order['billingAddress']['phoneNumber']);
        self::assertSame([['name' => 'Course', 'quantity' => 1, 'finalPrice' => 12.5]], $order['lineItems']);
        self::assertSame('PENDING', $order['paymentIntents'][0]['status']);
        self::assertSame(['preferredCountry' => 'EE'], $order['paymentIntents'][0]['paymentMethodMetadata']);
        self::assertSame(0, $order['availableForRefund']);
        self::assertTrue($order['isRefundableType']);
    }

    public function testTakesAmountsAsNumericStringsAndFloatSums(): void
    {
        $order = $this->createOrder(['grandTotal' => 0.1 + 0.2], ['amount' => '0.30']);

        self::assertSame('0.30', $order['grandTotal']);
    }

    public function testListsEveryWrongField(): void
    {
        $response = $this->apiPost('/orders', ['merchantReference' => '', 'grandTotal' => 1.005, 'currency' => 'USD', 'locale' => 'xx', 'expiresIn' => 2, 'payment' => ['method' => 'cash']]);
        self::assertSame(400, $response->status);
        $messages = $response->data()['message'];

        self::assertSame('Bad Request', $response->data()['error']);
        self::assertContains('merchantReference must be a non-empty string', $messages);
        self::assertContains('returnUrl must be a URL address', $messages);
        self::assertContains('notificationUrl must be a URL address', $messages);
        self::assertContains('grandTotal must be a number with at most 2 decimal places', $messages);
        self::assertContains('currency must be one of the following values: EUR, PLN', $messages);
        self::assertContains('locale must be one of the following values: de, en, et, fi, lt, lv, pl, ru', $messages);
        self::assertContains('expiresIn must be a whole number of minutes from 5 to 44640', $messages);
        self::assertContains('payment.method must be one of the following values: paymentInitiation, cardPayments, applePay, googlePay, mobilePay, blik', $messages);
    }

    public function testPaymentMustMatchTheOrder(): void
    {
        $response = $this->apiPost('/orders', $this->orderFields([], ['amount' => 12.49, 'currency' => 'PLN']));
        $messages = $response->data()['message'];

        self::assertContains('payment.amount must be equal to grandTotal', $messages);
        self::assertContains('payment.currency must be equal to currency', $messages);
    }

    public function testRefusesABankOfAnotherCurrencyOrNotOfTheStore(): void
    {
        $response = $this->apiPost('/orders', $this->orderFields([], ['methodOptions' => ['preferredProvider' => 'BPKOPLPW']]));
        self::assertSame(400, $response->status);
        self::assertContains('payment.methodOptions.preferredProvider BPKOPLPW is not a bank of this store for EUR', $response->data()['message']);

        $this->boot(['methods' => ['cardPayments']]);
        $response = $this->apiPost('/orders', $this->orderFields());
        self::assertContains('payment.method paymentInitiation is not enabled for this store', $response->data()['message']);
    }

    public function testAnEmptyPreferredBankCountsAsNone(): void
    {
        $order = $this->createOrder([], ['methodOptions' => ['preferredProvider' => '', 'preferredCountry' => '']]);

        self::assertSame('PENDING', $order['paymentStatus']);
    }

    public function testTheSameMerchantReferenceUpdatesTheOrderUntilItIsPaid(): void
    {
        $first = $this->createOrder(['merchantReference' => 'T-7']);
        $second = $this->createOrder(['merchantReference' => 'T-7', 'grandTotal' => 20], ['amount' => 20]);

        self::assertSame($first['uuid'], $second['uuid']);
        self::assertSame('20.00', $second['grandTotal']);

        $this->payByBank($second);
        $response = $this->apiPost('/orders', $this->orderFields(['merchantReference' => 'T-7']));
        self::assertSame(409, $response->status);
        self::assertSame('ALREADY_PAID_FOR', $response->data()['message']);
    }

    public function testAnOrderOfAnotherStoreOrNoneIsNotFound(): void
    {
        $response = $this->apiGet('/orders/00000000-0000-4000-8000-000000000000');

        self::assertSame(404, $response->status);
        self::assertSame('Not Found', $response->data()['error']);
    }

    public function testAnswersTheEndpointsItLeavesOutWith501(): void
    {
        self::assertSame(501, $this->apiPost('/sessions', [])->status);
        self::assertSame(501, $this->apiGet('/payouts')->status);
        self::assertSame(404, $this->apiGet('/nothing')->status);
    }

    public function testAPostNeedsItsTokenInData(): void
    {
        $response = $this->request('POST', '/api/orders', ['token' => 'x']);

        self::assertSame(400, $response->status);
        self::assertSame(['data must be a JWT string'], $response->data()['message']);
    }

    public function testServesTheBadgesAsPng(): void
    {
        $response = $this->request('GET', '/logos/LHVBEE22.png');

        self::assertSame(200, $response->status);
        self::assertSame('image/png', $response->headers['Content-Type']);
        self::assertStringStartsWith("\x89PNG", $response->body);
        self::assertSame(404, $this->request('GET', '/logos/NOTABANK.png')->status);
    }
}
