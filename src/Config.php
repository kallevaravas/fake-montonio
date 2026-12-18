<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The fake's settings. fromEnvironment() reads the FAKE_MONTONIO_* variables (README.md lists them); every setting has
 * a default, so the fake runs with no configuration at all.
 */
final class Config
{
    /** The payment methods the fake can offer, by Montonio's names */
    public const METHODS = ['paymentInitiation', 'cardPayments', 'applePay', 'googlePay', 'mobilePay', 'blik'];

    /** The countries Montonio has banks in */
    public const COUNTRIES = ['EE', 'LV', 'LT', 'FI', 'PL'];

    /**
     * @param string $accessKey the store's Access Key
     * @param string $secretKey the store's Secret Key, which signs every token both ways
     * @param string $storeName the store's name (storeName, the payment pages)
     * @param string $businessName the merchant's business name (businessName)
     * @param list<string> $methods the payment methods the store offers, from METHODS
     * @param list<string> $countries the countries whose banks the store offers, from COUNTRIES
     * @param bool $bankRefunds whether bank payments (paymentInitiation, EUR) can be refunded; Montonio needs them
     *                          switched on in its Partner System
     * @param string $webhookMode sync: the payment page sends the webhook before it sends the customer back; async: the
     *                            worker sends it within a second, so the customer may be back first
     * @param list<int> $webhookRetries seconds before each new try of a webhook that got no 200 or 201
     * @param int $webhookTimeout seconds a webhook may take
     * @param bool $webhookVerifyTls whether a webhook to https checks the shop's certificate
     * @param string $publicUrl the fake's address as the customer's browser reaches it; empty: the address the shop
     *                          called it by
     * @param int $processingSeconds how long a later bank answer (AUTHORIZED, then PAID; PAID, then VOIDED) and a
     *                               refund take
     * @param string $database the SQLite file
     */
    public function __construct(
        public readonly string $accessKey = 'fake-montonio-access-key',
        public readonly string $secretKey = 'fake-montonio-secret-key-0123456789',
        public readonly string $storeName = 'fake-montonio store',
        public readonly string $businessName = 'fake-montonio',
        public readonly array $methods = self::METHODS,
        public readonly array $countries = self::COUNTRIES,
        public readonly bool $bankRefunds = true,
        public readonly string $webhookMode = 'sync',
        public readonly array $webhookRetries = [5, 30, 120],
        public readonly int $webhookTimeout = 10,
        public readonly bool $webhookVerifyTls = true,
        public readonly string $publicUrl = '',
        public readonly int $processingSeconds = 10,
        public readonly string $database = ':memory:',
    ) {
        if (!in_array($webhookMode, ['sync', 'async'], true)) {
            throw new \InvalidArgumentException("Config: FAKE_MONTONIO_WEBHOOK_MODE must be sync or async, not {$webhookMode}");
        }
        if ($methods === [] || array_diff($methods, self::METHODS) !== []) {
            throw new \InvalidArgumentException('Config: FAKE_MONTONIO_METHODS takes ' . implode(', ', self::METHODS) . ', not ' . implode(', ', array_diff($methods, self::METHODS)));
        }
        if ($countries === [] || array_diff($countries, self::COUNTRIES) !== []) {
            throw new \InvalidArgumentException('Config: FAKE_MONTONIO_COUNTRIES takes ' . implode(', ', self::COUNTRIES) . ', not ' . implode(', ', array_diff($countries, self::COUNTRIES)));
        }
        if ($accessKey === '' || $secretKey === '') {
            throw new \InvalidArgumentException('Config: the access key and the secret key cannot be empty');
        }
    }

    /**
     * The settings from the FAKE_MONTONIO_* environment variables; an empty variable takes the default.
     *
     * @return self
     */
    public static function fromEnvironment(): self
    {
        $text = static function (string $name, string $default): string {
            $value = getenv('FAKE_MONTONIO_' . $name);

            return is_string($value) && trim($value) !== '' ? trim($value) : $default;
        };
        $list = static fn (string $value): array => array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $item): bool => $item !== '' && $item !== 'none'));
        $flag = static fn (string $name, bool $default): bool => in_array(strtolower($text($name, $default ? '1' : '0')), ['1', 'true', 'yes', 'on'], true);

        return new self(
            accessKey: $text('ACCESS_KEY', 'fake-montonio-access-key'),
            secretKey: $text('SECRET_KEY', 'fake-montonio-secret-key-0123456789'),
            storeName: $text('STORE_NAME', 'fake-montonio store'),
            businessName: $text('BUSINESS_NAME', 'fake-montonio'),
            methods: $list($text('METHODS', implode(',', self::METHODS))),
            countries: array_map('strtoupper', $list($text('COUNTRIES', implode(',', self::COUNTRIES)))),
            bankRefunds: $flag('BANK_REFUNDS', true),
            webhookMode: strtolower($text('WEBHOOK_MODE', 'sync')),
            webhookRetries: array_map('intval', $list($text('WEBHOOK_RETRY_SECONDS', '5,30,120'))),
            webhookTimeout: max(1, (int)$text('WEBHOOK_TIMEOUT', '10')),
            webhookVerifyTls: $flag('WEBHOOK_VERIFY_TLS', true),
            publicUrl: rtrim($text('PUBLIC_URL', ''), '/'),
            processingSeconds: max(0, (int)$text('PROCESSING_SECONDS', '10')),
            database: $text('DATABASE', sys_get_temp_dir() . '/fake-montonio.sqlite'),
        );
    }

    /**
     * The store's UUID (storeUuid, the id of GET /stores/payment-methods), the same for the same access key.
     *
     * @return string
     */
    public function storeUuid(): string
    {
        return Ids::fromHash(hash('sha256', 'store:' . $this->accessKey));
    }

    /**
     * Whether the store offers a payment method.
     *
     * @param string $method
     * @return bool
     */
    public function offers(string $method): bool
    {
        return in_array($method, $this->methods, true);
    }

    /**
     * The fake's address for the links it gives out: the configured public address, or the one the request came to.
     *
     * @param Request $request
     * @return string
     */
    public function baseUrl(Request $request): string
    {
        return $this->publicUrl !== '' ? $this->publicUrl : $request->baseUrl();
    }
}
