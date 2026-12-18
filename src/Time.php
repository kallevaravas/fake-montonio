<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Times as Montonio writes them: ISO 8601 in UTC with milliseconds and a Z (2026-12-18T10:27:32.000Z). The stored times
 * use the same form, so they compare as text.
 */
final class Time
{
    /**
     * A time as Montonio writes it.
     *
     * @param \DateTimeImmutable $time
     * @return string
     */
    public static function iso(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * Reads an ISO 8601 time with a Z or an offset, with or without fractions of a second; null when it is not one.
     *
     * @param string $value
     * @return \DateTimeImmutable|null
     */
    public static function parse(string $value): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
