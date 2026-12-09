<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

use Pam\Telegram\Exception\TransportException;

/** ext-curl transport. Keeps one handle so the TLS connection to the Bot API is reused. */
final class CurlTransport implements Transport
{
    private ?\CurlHandle $handle = null;

    public static function available(): bool
    {
        return \extension_loaded('curl');
    }

    public function request(
        string $method,
        #[\SensitiveParameter] string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxResponseBytes,
    ): Response {
        if ($this->handle === null) {
            $handle = curl_init();
            if ($handle === false) {
                throw new TransportException('Unable to initialise cURL.');
            }
            $this->handle = $handle;
        }
        $handle = $this->handle;
        curl_reset($handle);

        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $buffer = '';
        $tooLarge = false;
        $timeoutMs = max(1, (int) ceil($timeout * 1000));
        /** @var array<int, mixed> $options */
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min(10_000, $timeoutMs),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function (mixed $curl, string $chunk) use (&$buffer, &$tooLarge, $maxResponseBytes): int {
                if (strlen($buffer) + strlen($chunk) > $maxResponseBytes) {
                    $tooLarge = true;

                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ];
        if ($method !== 'GET') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($handle, $options);

        $ok = curl_exec($handle);
        if ($tooLarge) {
            throw new TransportException('Bot API response exceeded the size limit.');
        }
        if ($ok === false) {
            throw new TransportException('Bot API request failed: ' . curl_error($handle));
        }

        return new Response((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $buffer);
    }
}
