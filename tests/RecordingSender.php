<?php

declare(strict_types=1);

namespace FakeMontonio\Tests;

use FakeMontonio\Jwt;
use FakeMontonio\Sender;

/**
 * Records the webhooks instead of sending them, and answers with the status a test sets.
 */
final class RecordingSender implements Sender
{
    /** @var list<array{url: string, body: array<string, mixed>}> */
    public array $calls = [];

    /** The status every call gets; 0 for no answer */
    public int $status = 200;

    /**
     * Records the call.
     *
     * @param string $url
     * @param array<string, mixed> $body
     * @param int $timeout
     * @param bool $verifyTls
     * @return array{status: int, error: string}
     */
    public function post(string $url, array $body, int $timeout, bool $verifyTls): array
    {
        $this->calls[] = ['url' => $url, 'body' => $body];

        return ['status' => $this->status, 'error' => $this->status === 0 ? 'Connection refused' : ''];
    }

    /**
     * The token's contents of the last call's orderToken or refundToken.
     *
     * @param string $kind order or refund
     * @return array<string, mixed>
     */
    public function lastToken(string $kind = 'order'): array
    {
        for ($i = count($this->calls) - 1; $i >= 0; $i--) {
            $token = $this->calls[$i]['body'][$kind . 'Token'] ?? null;
            if (is_string($token)) {
                return Jwt::payload($token);
            }
        }

        return [];
    }
}
