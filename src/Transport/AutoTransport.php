<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

/**
 * Picks the best available transport: cURL (keep-alive, happy-eyeballs IPv4/IPv6),
 * then the PAM runtime client, then PHP streams. Pass `new PamTransport()` to the
 * Api explicitly to keep webhook replies non-blocking inside a PAM request Fiber.
 */
final class AutoTransport implements Transport
{
    private ?PamTransport $pam = null;
    private ?CurlTransport $curl = null;
    private ?StreamTransport $stream = null;

    public function request(
        string $method,
        #[\SensitiveParameter] string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxResponseBytes,
    ): Response {
        return $this->pick()->request($method, $url, $headers, $body, $timeout, $maxResponseBytes);
    }

    private function pick(): Transport
    {
        if (CurlTransport::available()) {
            return $this->curl ??= new CurlTransport();
        }
        if (PamTransport::available()) {
            return $this->pam ??= new PamTransport();
        }

        return $this->stream ??= new StreamTransport();
    }
}
