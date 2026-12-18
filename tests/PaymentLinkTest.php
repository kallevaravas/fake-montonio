<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

/**
 * Payment links: the link, its page, the order it makes and when it closes.
 */
final class PaymentLinkTest extends TestCase
{
    /**
     * Creates a payment link of 9.90 EUR and returns the answer's data.
     *
     * @param array<string, mixed> $fields over the defaults
     * @return array<string, mixed>
     */
    private function createLink(array $fields = []): array
    {
        $response = $this->apiPost('/payment-links', $fields + [
            'description' => 'Invoice 77',
            'currency' => 'EUR',
            'amount' => 9.9,
            'locale' => 'et',
            'askAdditionalInfo' => true,
            'expiresAt' => '2026-12-25T10:00:00.000Z',
            'notificationUrl' => self::NOTIFY,
        ]);
        self::assertSame(201, $response->status, $response->body);

        return $response->data();
    }

    public function testCreatesALinkWithItsShortUrl(): void
    {
        $link = $this->createLink();

        self::assertSame('http://fake.test/pl/' . $link['uuid'], $link['url']);
        self::assertMatchesRegularExpression('~^http://fake\.test/pl/[a-z]{3}-[a-z]{3}-[a-z]{4}$~', $link['shortUrl']);
        self::assertStringContainsString('Invoice 77', $this->request('GET', self::local((string)$link['shortUrl']))->body);
    }

    public function testThePageAsksTheDetailsThenMakesAnOrderOfTheLink(): void
    {
        $link = $this->createLink();
        $path = self::local((string)$link['url']);
        $page = $this->request('GET', $path);
        self::assertStringContainsString('name="firstName"', $page->body);
        self::assertStringContainsString('data-method="paymentInitiation"', $page->body);

        $refused = $this->request('POST', $path, null, ['method' => 'paymentInitiation', 'firstName' => 'Jaan']);
        self::assertStringContainsString('Fill in your first name, last name and email.', $refused->body);

        $response = $this->request('POST', $path, null, ['method' => 'paymentInitiation', 'firstName' => 'Jaan', 'lastName' => 'Tamm', 'email' => 'jaan@example.com']);
        self::assertSame(303, $response->status);
        $orders = $this->request('GET', '/_fake/orders')->data()['orders'];
        self::assertSame('http://fake.test/' . $orders[0]['uuid'], $response->headers['Location']);
        self::assertSame('9.90', $orders[0]['grandTotal']);
        self::assertSame('Jaan', $orders[0]['billingAddress']['firstName']);
        self::assertSame(['paymentDescription' => 'Invoice 77'], $orders[0]['paymentIntents'][0]['paymentMethodMetadata']);

        // Without a returnUrl the customer comes back to the order's own page, Montonio's thank-you page
        $back = $this->payByBank(['paymentUrl' => $response->headers['Location']]);
        self::assertSame($response->headers['Location'], $back->headers['Location']);
        self::assertSame($link['uuid'], $this->sender->lastToken()['paymentLinkUuid']);
        self::assertSame('Jaan Tamm', $this->sender->lastToken()['senderName']);
    }

    public function testAOneTimeLinkClosesOnceItIsPaid(): void
    {
        $link = $this->createLink(['type' => 'one_time', 'merchantReference' => 'INV-77', 'askAdditionalInfo' => false, 'returnUrl' => self::RETURN]);
        $path = self::local((string)$link['url']);
        $order = $this->request('POST', $path, null, ['method' => 'cardPayments']);
        $this->request('POST', self::local($order->headers['Location']), null, ['outcome' => 'pay']);

        self::assertSame('INV-77', $this->sender->lastToken()['merchantReference']);
        self::assertSame(410, $this->request('GET', $path)->status);
        self::assertStringContainsString('This payment link has been paid.', $this->request('GET', $path)->body);
    }

    public function testAnExpiredLinkIsClosed(): void
    {
        $link = $this->createLink(['expiresAt' => '2026-12-18T10:30:00Z']);
        $this->clock->advance(1800);

        self::assertSame(410, $this->request('GET', self::local((string)$link['url']))->status);
    }

    public function testRefusesWhatMontonioRefuses(): void
    {
        $response = $this->apiPost('/payment-links', [
            'description' => '', 'currency' => 'EUR', 'amount' => 1, 'locale' => 'et', 'askAdditionalInfo' => 'yes',
            'expiresAt' => '2026-12-17T10:00:00Z', 'merchantReference' => 'M-1', 'showShippingOptions' => true,
        ]);
        $messages = $response->data()['message'];

        self::assertSame(400, $response->status);
        self::assertContains('description must be a non-empty string', $messages);
        self::assertContains('askAdditionalInfo must be a boolean value', $messages);
        self::assertContains('expiresAt must be in the future', $messages);
        self::assertContains('merchantReference can only be used with one_time payment links', $messages);
        self::assertContains('showShippingOptions: the store has no active shipping methods', $messages);
    }
}
