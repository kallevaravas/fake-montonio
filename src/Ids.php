<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * The identifiers Montonio gives out: UUIDs for orders, payment intents, refunds, payment links and the store.
 */
final class Ids
{
    /**
     * A random UUID (version 4).
     *
     * @return string
     */
    public static function uuid(): string
    {
        return self::fromHash(bin2hex(random_bytes(16)));
    }

    /**
     * A UUID (version 4 in form) made from the first 32 hex digits of a hash, so the same input gives the same UUID.
     *
     * @param string $hex at least 32 hex digits
     * @return string
     */
    public static function fromHash(string $hex): string
    {
        $bytes = (string)hex2bin(substr($hex, 0, 32));
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * A short random id for a payment link's shortUrl (aaa-bbb-cccc).
     *
     * @return string
     */
    public static function short(): string
    {
        $letters = 'abcdefghijkmnpqrstuvwxyz';
        $id = '';
        foreach ([3, 3, 4] as $i => $length) {
            $id .= ($i > 0 ? '-' : '');
            for ($n = 0; $n < $length; $n++) {
                $id .= $letters[random_int(0, strlen($letters) - 1)];
            }
        }

        return $id;
    }
}
