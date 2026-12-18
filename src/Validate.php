<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The checks of the API's requests. Each check collects every wrong field and refuses the request with the whole list,
 * the way Montonio answers a 400. The wording of the messages is the fake's own where Montonio's documentation gives
 * none.
 */
final class Validate
{
    /** The languages of Montonio's payment pages */
    public const LOCALES = ['de', 'en', 'et', 'fi', 'lt', 'lv', 'pl', 'ru'];

    /** The currencies Montonio takes */
    public const CURRENCIES = ['EUR', 'PLN'];

    /** An order's payment time without expiresIn, and its limits, in minutes */
    public const EXPIRES_DEFAULT = 30;
    public const EXPIRES_MIN = 5;
    public const EXPIRES_MAX = 44640;

    /** The fields of an address */
    private const ADDRESS = [
        'firstName', 'lastName', 'email', 'phoneNumber', 'phoneCountry', 'addressLine1', 'addressLine2', 'locality',
        'region', 'country', 'postalCode', 'companyName', 'companyLegalName', 'companyRegCode', 'companyVatNumber',
    ];

    /**
     * The order of POST /orders.
     *
     * @param array<string, mixed> $data the token's payload
     * @param Config $config
     * @param Methods $methods
     * @return array{merchant_reference: string, return_url: string, notification_url: string, grand_total: int, currency: string, locale: string, method: string, method_display: string|null, method_options: array<string, mixed>, provider_code: string|null, provider_country: string|null, expires_in: int, billing: array<string, mixed>|null, shipping: array<string, mixed>|null, line_items: list<array<string, mixed>>|null}
     */
    public static function order(array $data, Config $config, Methods $methods): array
    {
        $problems = [];
        $reference = $data['merchantReference'] ?? null;
        if (!is_string($reference) && !is_int($reference) || trim((string)$reference) === '') {
            $problems[] = 'merchantReference must be a non-empty string';
        }
        foreach (['returnUrl', 'notificationUrl'] as $field) {
            if (!self::url($data[$field] ?? null)) {
                $problems[] = "{$field} must be a URL address";
            }
        }
        $total = Money::cents($data['grandTotal'] ?? null);
        if ($total === null) {
            $problems[] = 'grandTotal must be a number with at most 2 decimal places';
        } elseif ($total === 0) {
            $problems[] = 'grandTotal must be greater than 0';
        }
        $currency = $data['currency'] ?? null;
        if (!in_array($currency, self::CURRENCIES, true)) {
            $problems[] = 'currency must be one of the following values: ' . implode(', ', self::CURRENCIES);
            $currency = null;
        }
        $locale = $data['locale'] ?? null;
        if (!in_array($locale, self::LOCALES, true)) {
            $problems[] = 'locale must be one of the following values: ' . implode(', ', self::LOCALES);
        }
        $expires = $data['expiresIn'] ?? null;
        if ($expires !== null && (!is_int($expires) || $expires < self::EXPIRES_MIN || $expires > self::EXPIRES_MAX)) {
            $problems[] = 'expiresIn must be a whole number of minutes from ' . self::EXPIRES_MIN . ' to ' . self::EXPIRES_MAX;
        }
        $billing = self::address($data['billingAddress'] ?? null, 'billingAddress', $problems);
        $shipping = self::address($data['shippingAddress'] ?? null, 'shippingAddress', $problems);
        $items = self::lineItems($data['lineItems'] ?? null, $problems);

        $payment = $data['payment'] ?? null;
        $method = null;
        $options = [];
        $provider = null;
        $country = null;
        if (!is_array($payment) || array_is_list($payment)) {
            $problems[] = 'payment must be an object';
        } else {
            $method = $payment['method'] ?? null;
            if (!is_string($method) || !isset(Methods::METHODS[$method])) {
                $problems[] = 'payment.method must be one of the following values: ' . implode(', ', array_keys(Methods::METHODS));
                $method = null;
            } elseif (!$config->offers($method)) {
                $problems[] = "payment.method {$method} is not enabled for this store";
            } elseif ($currency !== null && !in_array($currency, Methods::METHODS[$method]['currencies'], true)) {
                $problems[] = "payment.method {$method} does not take {$currency}";
            }
            if (Money::cents($payment['amount'] ?? null) !== $total) {
                $problems[] = 'payment.amount must be equal to grandTotal';
            }
            if (($payment['currency'] ?? null) !== $currency) {
                $problems[] = 'payment.currency must be equal to currency';
            }
            if (isset($payment['methodDisplay']) && !is_string($payment['methodDisplay'])) {
                $problems[] = 'payment.methodDisplay must be a string';
            }
            $options = $payment['methodOptions'] ?? [];
            if (!is_array($options) || $options !== [] && array_is_list($options)) {
                $problems[] = 'payment.methodOptions must be an object';
                $options = [];
            }
            [$provider, $country] = self::bank($options['preferredProvider'] ?? null, $options['preferredCountry'] ?? null, 'payment.methodOptions.', $method === 'paymentInitiation' ? $currency : null, $methods, $problems);
        }

        if ($problems !== []) {
            throw ApiError::invalid($problems);
        }

        return [
            'merchant_reference' => trim((string)$reference),
            'return_url' => (string)$data['returnUrl'],
            'notification_url' => (string)$data['notificationUrl'],
            'grand_total' => (int)$total,
            'currency' => (string)$currency,
            'locale' => (string)$locale,
            'method' => (string)$method,
            'method_display' => is_array($payment) && is_string($payment['methodDisplay'] ?? null) ? $payment['methodDisplay'] : null,
            'method_options' => $options,
            'provider_code' => $provider,
            'provider_country' => $country,
            'expires_in' => is_int($expires) ? $expires : self::EXPIRES_DEFAULT,
            'billing' => $billing,
            'shipping' => $shipping,
            'line_items' => $items,
        ];
    }

    /**
     * The refund of POST /refunds. The amount's limits depend on the order and are checked by the gateway.
     *
     * @param array<string, mixed> $data the token's payload
     * @return array{order_uuid: string, amount: int, idempotency_key: string}
     */
    public static function refund(array $data): array
    {
        $problems = [];
        $order = $data['orderUuid'] ?? null;
        if (!is_string($order) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $order) !== 1) {
            $problems[] = 'orderUuid must be a UUID';
        }
        $amount = Money::cents($data['amount'] ?? null);
        if ($amount === null) {
            $problems[] = 'amount must be a number with at most 2 decimal places';
        }
        $key = $data['idempotencyKey'] ?? null;
        if (!is_string($key) || trim($key) === '') {
            $problems[] = 'idempotencyKey must be a non-empty string';
        }
        if ($problems !== []) {
            throw ApiError::invalid($problems);
        }

        return ['order_uuid' => strtolower((string)$order), 'amount' => (int)$amount, 'idempotency_key' => (string)$key];
    }

    /**
     * The payment link of POST /payment-links.
     *
     * @param array<string, mixed> $data the token's payload
     * @param Methods $methods
     * @param \DateTimeImmutable $now
     * @return array{description: string, amount: int, currency: string, locale: string, type: string, ask_info: bool, expires_at: string, notification_url: string|null, return_url: string|null, merchant_reference: string|null, payment_reference: string|null, preferred_provider: string|null, preferred_country: string|null}
     */
    public static function link(array $data, Methods $methods, \DateTimeImmutable $now): array
    {
        $problems = [];
        $description = $data['description'] ?? null;
        if (!is_string($description) || trim($description) === '') {
            $problems[] = 'description must be a non-empty string';
        }
        $amount = Money::cents($data['amount'] ?? null);
        if ($amount === null || $amount === 0) {
            $problems[] = 'amount must be a number greater than 0 with at most 2 decimal places';
        }
        $currency = $data['currency'] ?? null;
        if (!in_array($currency, self::CURRENCIES, true)) {
            $problems[] = 'currency must be one of the following values: ' . implode(', ', self::CURRENCIES);
            $currency = null;
        }
        $locale = $data['locale'] ?? null;
        if (!in_array($locale, self::LOCALES, true)) {
            $problems[] = 'locale must be one of the following values: ' . implode(', ', self::LOCALES);
        }
        if (!is_bool($data['askAdditionalInfo'] ?? null)) {
            $problems[] = 'askAdditionalInfo must be a boolean value';
        }
        $expires = is_string($data['expiresAt'] ?? null) ? Time::parse($data['expiresAt']) : null;
        if ($expires === null) {
            $problems[] = 'expiresAt must be a valid ISO 8601 date string';
        } elseif ($expires <= $now) {
            $problems[] = 'expiresAt must be in the future';
        }
        $type = $data['type'] ?? 'reusable';
        if (!in_array($type, ['reusable', 'one_time'], true)) {
            $problems[] = 'type must be one of the following values: reusable, one_time';
        }
        foreach (['notificationUrl', 'returnUrl'] as $field) {
            if (isset($data[$field]) && !self::url($data[$field])) {
                $problems[] = "{$field} must be a URL address";
            }
        }
        $reference = $data['merchantReference'] ?? null;
        if ($reference !== null && (!is_string($reference) || trim($reference) === '')) {
            $problems[] = 'merchantReference must be a non-empty string';
        } elseif ($reference !== null && $type !== 'one_time') {
            $problems[] = 'merchantReference can only be used with one_time payment links';
        }
        if (isset($data['paymentReference']) && !is_string($data['paymentReference'])) {
            $problems[] = 'paymentReference must be a string';
        }
        if (($data['showShippingOptions'] ?? false) === true) {
            $problems[] = 'showShippingOptions: the store has no active shipping methods';
        }
        [$provider, $country] = self::bank($data['preferredProvider'] ?? null, $data['preferredCountry'] ?? null, '', $currency, $methods, $problems);

        if ($problems !== []) {
            throw ApiError::invalid($problems);
        }

        return [
            'description' => trim((string)$description),
            'amount' => (int)$amount,
            'currency' => (string)$currency,
            'locale' => (string)$locale,
            'type' => (string)$type,
            'ask_info' => (bool)$data['askAdditionalInfo'],
            'expires_at' => Time::iso($expires ?? $now),
            'notification_url' => is_string($data['notificationUrl'] ?? null) ? $data['notificationUrl'] : null,
            'return_url' => is_string($data['returnUrl'] ?? null) ? $data['returnUrl'] : null,
            'merchant_reference' => is_string($reference) ? trim($reference) : null,
            'payment_reference' => is_string($data['paymentReference'] ?? null) ? $data['paymentReference'] : null,
            'preferred_provider' => $provider,
            'preferred_country' => $country,
        ];
    }

    /**
     * An address with every field Montonio answers with, null for the missing ones; null when there is no address.
     *
     * @param mixed $address
     * @param string $field
     * @param list<string> $problems
     * @return array<string, mixed>|null
     */
    private static function address(mixed $address, string $field, array &$problems): ?array
    {
        if ($address === null) {
            return null;
        }
        if (!is_array($address) || $address !== [] && array_is_list($address)) {
            $problems[] = "{$field} must be an object";

            return null;
        }
        $clean = [];
        foreach (self::ADDRESS as $key) {
            $value = $address[$key] ?? null;
            if ($value !== null && !is_string($value) && !is_int($value)) {
                $problems[] = "{$field}.{$key} must be a string";
            }
            $clean[$key] = $value !== null && $value !== '' ? (string)$value : null;
        }

        return $clean;
    }

    /**
     * The line items; every field is required when the list is there. Null when there is no list.
     *
     * @param mixed $items
     * @param list<string> $problems
     * @return list<array<string, mixed>>|null
     */
    private static function lineItems(mixed $items, array &$problems): ?array
    {
        if ($items === null) {
            return null;
        }
        if (!is_array($items) || !array_is_list($items)) {
            $problems[] = 'lineItems must be an array';

            return null;
        }
        $clean = [];
        foreach ($items as $i => $item) {
            if (!is_array($item)) {
                $problems[] = "lineItems.{$i} must be an object";
                continue;
            }
            if (!is_string($item['name'] ?? null) || $item['name'] === '') {
                $problems[] = "lineItems.{$i}.name must be a non-empty string";
            }
            if (!is_int($item['quantity'] ?? null) || $item['quantity'] < 1) {
                $problems[] = "lineItems.{$i}.quantity must be a whole number of at least 1";
            }
            $price = Money::cents($item['finalPrice'] ?? null);
            if ($price === null) {
                $problems[] = "lineItems.{$i}.finalPrice must be a number with at most 2 decimal places";
            }
            $clean[] = ['name' => $item['name'] ?? null, 'quantity' => $item['quantity'] ?? null, 'finalPrice' => $price !== null ? Money::amount($price) : null];
        }

        return $clean;
    }

    /**
     * The preferred bank and country: an empty value counts as none; a bank must be one of the store's, for the
     * currency when one is given.
     *
     * @param mixed $provider
     * @param mixed $country
     * @param string $prefix the fields' path in the messages
     * @param string|null $currency
     * @param Methods $methods
     * @param list<string> $problems
     * @return array{0: string|null, 1: string|null}
     */
    private static function bank(mixed $provider, mixed $country, string $prefix, ?string $currency, Methods $methods, array &$problems): array
    {
        $provider = is_string($provider) && $provider !== '' ? $provider : null;
        $country = is_string($country) && $country !== '' ? strtoupper($country) : null;
        if ($country !== null && !in_array($country, Config::COUNTRIES, true)) {
            $problems[] = "{$prefix}preferredCountry must be one of the following values: " . implode(', ', Config::COUNTRIES);
            $country = null;
        }
        if ($provider === null || $currency === null) {
            return [$provider, $country];
        }
        foreach ($methods->banksFor($currency) as $bankCountry => $banks) {
            if (isset($banks[$provider]) && ($country === null || $country === $bankCountry)) {
                return [$provider, $country ?? $bankCountry];
            }
        }
        $problems[] = "{$prefix}preferredProvider {$provider} is not a bank of this store" . ($country !== null ? " in {$country}" : '') . " for {$currency}";

        return [null, $country];
    }

    /**
     * Whether a value is an absolute http or https address.
     *
     * @param mixed $value
     * @return bool
     */
    private static function url(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string)parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true);
    }
}
