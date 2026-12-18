<?php

declare(strict_types=1);

namespace FakeMontonio;

/**
 * Sends webhooks with curl, as Montonio does: a JSON POST with the User-Agent MontonioWebhooks/1.0. Redirects are not
 * followed: the webhook expects the answer itself.
 */
final class CurlSender implements Sender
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
    public function post(string $url, array $body, int $timeout, bool $verifyTls): array
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string)json_encode($body),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
            CURLOPT_USERAGENT => 'MontonioWebhooks/1.0',
            CURLOPT_SSL_VERIFYPEER => $verifyTls,
            CURLOPT_SSL_VERIFYHOST => $verifyTls ? 2 : 0,
        ]);
        curl_exec($curl);

        return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'error' => curl_error($curl)];
    }
}
