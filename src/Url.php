<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Address building.
 */
final class Url
{
    /**
     * Adds query parameters to an address, keeping its own query and fragment: the shop's return address may carry
     * parameters of its own.
     *
     * @param string $url
     * @param array<string, string|int|null> $params
     * @return string
     */
    public static function withQuery(string $url, array $params): string
    {
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        if ($query === '') {
            return $url . $fragment;
        }
        $glue = !str_contains($url, '?') ? '?' : (str_ends_with($url, '?') || str_ends_with($url, '&') ? '' : '&');

        return $url . $glue . $query . $fragment;
    }
}
