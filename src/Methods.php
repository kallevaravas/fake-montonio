<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The payment methods and banks the fake offers, as Montonio's GET /stores/payment-methods lists them. The banks are
 * the ones Montonio's documentation lists per country, with their codes (BIC); FAKE_MONTONIO_METHODS and
 * FAKE_MONTONIO_COUNTRIES narrow the list. The logos are plain badges with the name, drawn by the fake.
 */
final class Methods
{
    /** Each method: its page's name, the processor Montonio names, its currencies and the page it uses */
    public const METHODS = [
        'paymentInitiation' => ['name' => 'Bank payment', 'processor' => 'montonio', 'currencies' => ['EUR', 'PLN'], 'kind' => 'bank'],
        'cardPayments' => ['name' => 'Card payment', 'processor' => 'adyen', 'currencies' => ['EUR', 'PLN'], 'kind' => 'card'],
        'applePay' => ['name' => 'Apple Pay', 'processor' => 'adyen', 'currencies' => ['EUR', 'PLN'], 'kind' => 'card'],
        'googlePay' => ['name' => 'Google Pay', 'processor' => 'adyen', 'currencies' => ['EUR', 'PLN'], 'kind' => 'card'],
        'mobilePay' => ['name' => 'MobilePay', 'processor' => 'adyen', 'currencies' => ['EUR'], 'kind' => 'card'],
        'blik' => ['name' => 'BLIK', 'processor' => 'blik', 'currencies' => ['PLN'], 'kind' => 'blik'],
    ];

    /** The countries' names on the payment page */
    public const COUNTRY_NAMES = ['EE' => 'Estonia', 'LV' => 'Latvia', 'LT' => 'Lithuania', 'FI' => 'Finland', 'PL' => 'Poland'];

    /** The banks of each country: code => name. Revolut is in every country, under one code. */
    private const BANKS = [
        'EE' => [
            'HABAEE2X' => 'Swedbank Eesti', 'EEUHEE2X' => 'SEB Eesti', 'LHVBEE22' => 'LHV', 'RIKOEE22' => 'Luminor Eesti',
            'EKRDEE22' => 'Coop Pank', 'PARXEE22' => 'Citadele Eesti', 'RVUALT2V' => 'Revolut',
        ],
        'LV' => [
            'HABALV22' => 'Swedbank Latvija', 'UNLALV2X' => 'SEB Latvija', 'PARXLV22' => 'Citadele Latvija',
            'RIKOLV2X' => 'Luminor Latvija', 'RVUALT2V' => 'Revolut',
        ],
        'LT' => [
            'HABALT22' => 'Swedbank Lietuva', 'CBVILT2X' => 'SEB Lietuva', 'AGBLLT2X' => 'Luminor Lietuva',
            'CBSBLT26' => 'Šiaulių bankas', 'MDBALT22' => 'Medicinos bankas', 'INDULT2X' => 'Citadele Lietuva',
            'RVUALT2V' => 'Revolut',
        ],
        'FI' => [
            'OKOYFIHH' => 'OP', 'NDEAFIHH' => 'Nordea', 'DABAFIHH' => 'Danske Bank', 'ITELFIHH' => 'Säästöpankki',
            'POPFFI22' => 'POP Pankki', 'SBANFIHH' => 'S-Pankki', 'AABAFI22' => 'Alandsbanken', 'RVUALT2V' => 'Revolut',
        ],
        'PL' => [
            'BPKOPLPW' => 'PKO Bank Polski', 'PKOPPLPW' => 'Bank Pekao', 'BREXPLPW' => 'mBank', 'WBKPPLPP' => 'Santander',
            'INGBPLPW' => 'Ing', 'ALBPPLPW' => 'Alior', 'PPABPLPK' => 'BNP Paribas', 'BIGBPLPW' => 'Millennium Bank',
            'IBNKPAPA' => 'Inteligo', 'AGRIPLPR' => 'Crédit Agricole', 'RVUALT2V' => 'Revolut',
        ],
    ];

    /**
     * @param Config $config
     */
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * The currencies of a bank: PLN in Poland, EUR elsewhere, both for Revolut.
     *
     * @param string $code
     * @param string $country
     * @return list<string>
     */
    public static function bankCurrencies(string $code, string $country): array
    {
        if ($code === 'RVUALT2V') {
            return ['EUR', 'PLN'];
        }

        return $country === 'PL' ? ['PLN'] : ['EUR'];
    }

    /**
     * The store's banks of a country (code => name); none when the country is not offered.
     *
     * @param string $country
     * @return array<string, string>
     */
    public function banks(string $country): array
    {
        return in_array($country, $this->config->countries, true) && $this->config->offers('paymentInitiation') ? self::BANKS[$country] : [];
    }

    /**
     * The currency of a country's bank list: PLN in Poland, EUR elsewhere.
     *
     * @param string $country
     * @return string
     */
    public static function countryCurrency(string $country): string
    {
        return $country === 'PL' ? 'PLN' : 'EUR';
    }

    /**
     * The store's banks for a currency, by country (country => code => name). A country's list is only for its own
     * currency, so a EUR order shows no Polish list, even though Revolut there takes EUR too.
     *
     * @param string $currency
     * @return array<string, array<string, string>>
     */
    public function banksFor(string $currency): array
    {
        $list = [];
        foreach ($this->config->countries as $country) {
            if (self::countryCurrency($country) !== $currency) {
                continue;
            }
            foreach ($this->banks($country) as $code => $name) {
                if (in_array($currency, self::bankCurrencies($code, $country), true)) {
                    $list[$country][$code] = $name;
                }
            }
        }

        return $list;
    }

    /**
     * A bank's name, from the given country or else any of the store's; null when the store has no such bank.
     *
     * @param string $code
     * @param string|null $country
     * @return string|null
     */
    public function bankName(string $code, ?string $country): ?string
    {
        if ($country !== null && isset($this->banks($country)[$code])) {
            return $this->banks($country)[$code];
        }
        foreach ($this->config->countries as $other) {
            if (isset($this->banks($other)[$code])) {
                return $this->banks($other)[$code];
            }
        }

        return null;
    }

    /**
     * The label of a logo: a bank's name by its code, or a method's name; null for anything else.
     *
     * @param string $key
     * @return string|null
     */
    public function logoLabel(string $key): ?string
    {
        if (isset(self::METHODS[$key])) {
            return self::METHODS[$key]['name'];
        }

        return $this->bankName($key, null);
    }

    /**
     * The answer of GET /stores/payment-methods: the store, its methods and, for paymentInitiation, its banks per
     * country.
     *
     * @param string $baseUrl the fake's address for the logos
     * @return array<string, mixed>
     */
    public function catalogue(string $baseUrl): array
    {
        $methods = [];
        foreach ($this->config->methods as $method) {
            if ($method !== 'paymentInitiation') {
                $methods[$method] = ['processor' => self::METHODS[$method]['processor'], 'logoUrl' => $baseUrl . '/logos/' . $method . '.png'];
                continue;
            }
            $setup = [];
            foreach ($this->config->countries as $country) {
                $banks = [];
                foreach ($this->banks($country) as $code => $name) {
                    $banks[] = ['code' => $code, 'name' => $name, 'logoUrl' => $baseUrl . '/logos/' . $code . '.png', 'supportedCurrencies' => self::bankCurrencies($code, $country)];
                }
                $setup[$country] = ['supportedCurrencies' => [self::countryCurrency($country)], 'paymentMethods' => $banks];
            }
            $methods[$method] = ['processor' => 'montonio', 'setup' => $setup];
        }

        return ['id' => $this->config->storeUuid(), 'name' => $this->config->storeName, 'paymentMethods' => $methods];
    }
}
