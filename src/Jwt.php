<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * JSON Web Tokens signed with HS256, the way Montonio and the shop sign everything they send each other: the shop's
 * requests, and the order and refund tokens the fake sends back.
 */
final class Jwt
{
    /**
     * Signs a payload with the secret key.
     *
     * @param array<string, mixed> $payload
     * @param string $secret
     * @return string
     */
    public static function sign(array $payload, string $secret): string
    {
        $head = self::encode((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = self::encode((string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $head . '.' . $body . '.' . self::encode(hash_hmac('sha256', $head . '.' . $body, $secret, true));
    }

    /**
     * A shop's token, checked as Montonio checks one: its access key must be the store's (401 STORE_NOT_FOUND), it must
     * be HS256 and signed with the store's secret key (403), and its exp must be in the future (403).
     *
     * @param string $token
     * @param Config $config
     * @param \DateTimeImmutable $now
     * @return array<string, mixed> the payload
     */
    public static function verify(string $token, Config $config, \DateTimeImmutable $now): array
    {
        if ($token === '') {
            throw new ApiError(401, 'Unauthorized');
        }
        $parts = explode('.', $token);
        $head = count($parts) === 3 ? json_decode(self::decode($parts[0]), true) : null;
        $payload = count($parts) === 3 ? json_decode(self::decode($parts[1]), true) : null;
        if (!is_array($head) || !is_array($payload) || array_is_list($payload) && $payload !== []) {
            throw new ApiError(403, 'INVALID_TOKEN');
        }
        if (!is_string($payload['accessKey'] ?? null) || !hash_equals($config->accessKey, $payload['accessKey'])) {
            throw new ApiError(401, 'STORE_NOT_FOUND');
        }
        $signature = self::encode(hash_hmac('sha256', $parts[0] . '.' . $parts[1], $config->secretKey, true));
        if (($head['alg'] ?? null) !== 'HS256' || !hash_equals($signature, $parts[2])) {
            throw new ApiError(403, 'INVALID_TOKEN');
        }
        if (!is_int($payload['exp'] ?? null) || $payload['exp'] <= $now->getTimestamp()) {
            throw new ApiError(403, 'TOKEN_EXPIRED');
        }

        return $payload;
    }

    /**
     * Reads a token's payload without checking it (the tests, and the dashboard's view of what was sent).
     *
     * @param string $token
     * @return array<string, mixed>
     */
    public static function payload(string $token): array
    {
        $parts = explode('.', $token);
        $payload = count($parts) === 3 ? json_decode(self::decode($parts[1]), true) : null;

        return is_array($payload) ? $payload : [];
    }

    /**
     * Base64url without padding.
     *
     * @param string $data
     * @return string
     */
    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Base64url, with or without padding; '' when it is not base64url.
     *
     * @param string $data
     * @return string
     */
    private static function decode(string $data): string
    {
        return (string)base64_decode(strtr($data, '-_', '+/'), true);
    }
}
