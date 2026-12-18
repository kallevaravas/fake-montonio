<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

use FakeMontonio\ApiError;
use FakeMontonio\Config;
use FakeMontonio\Ids;
use FakeMontonio\Jwt;
use FakeMontonio\Logo;
use FakeMontonio\Money;
use FakeMontonio\Url;

/**
 * The small parts: amounts, tokens, ids, badges, addresses and the settings.
 */
final class UnitTest extends \PHPUnit\Framework\TestCase
{
    public function testCents(): void
    {
        self::assertSame(1250, Money::cents(12.5));
        self::assertSame(1250, Money::cents('12.50'));
        self::assertSame(1200, Money::cents(12));
        self::assertSame(30, Money::cents(0.1 + 0.2));
        self::assertNull(Money::cents(12.345));
        self::assertNull(Money::cents(-1));
        self::assertNull(Money::cents('1e3'));
        self::assertNull(Money::cents(true));
        self::assertSame('12.5', Money::plain(1250));
        self::assertSame('10', Money::plain(1000));
        self::assertSame('0.05', Money::plain(5));
    }

    public function testATokenSignedHereVerifies(): void
    {
        $config = new Config();
        $now = new \DateTimeImmutable('2026-12-18T10:00:00Z');
        $token = Jwt::sign(['accessKey' => $config->accessKey, 'exp' => $now->getTimestamp() + 60, 'name' => 'Šiauliai'], $config->secretKey);

        self::assertSame('Šiauliai', Jwt::verify($token, $config, $now)['name']);
        $this->expectException(ApiError::class);
        Jwt::verify($token, $config, $now->modify('+60 seconds'));
    }

    public function testIds(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', Ids::uuid());
        self::assertSame((new Config())->storeUuid(), (new Config())->storeUuid());
        self::assertNotSame((new Config())->storeUuid(), (new Config(accessKey: 'other'))->storeUuid());
        self::assertMatchesRegularExpression('/^[a-z]{3}-[a-z]{3}-[a-z]{4}$/', Ids::short());
    }

    public function testBadgesArePngsOfTheirSize(): void
    {
        $size = getimagesizefromstring(Logo::png('Šiaulių bankas'));

        self::assertIsArray($size);
        self::assertSame([120, 48, 'image/png'], [$size[0], $size[1], $size['mime']]);
    }

    public function testWithQuery(): void
    {
        self::assertSame('https://a.test/r?x=1&order-token=t#f', Url::withQuery('https://a.test/r?x=1#f', ['order-token' => 't']));
        self::assertSame('https://a.test/r?order-token=t', Url::withQuery('https://a.test/r', ['order-token' => 't']));
    }

    public function testRefusesSettingsItCannotUse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Config(methods: ['bnpl']);
    }
}
