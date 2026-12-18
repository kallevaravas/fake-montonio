<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Sends a webhook to a shop. The tests swap in one that only records the calls.
 */
interface Sender
{
    /**
     * POSTs a JSON body and reports the answer's status, 0 when there was no answer.
     *
     * @param string $url
     * @param array<string, mixed> $body
     * @param int $timeout seconds
     * @param bool $verifyTls whether https checks the certificate
     * @return array{status: int, error: string}
     */
    public function post(string $url, array $body, int $timeout, bool $verifyTls): array;
}
