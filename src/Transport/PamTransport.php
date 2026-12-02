<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

use Pam\Telegram\Exception\TransportException;

/**
 * Uses the PAM runtime HTTP client. Inside a PAM request Fiber the request is
 * handed to Tokio, so other requests of the same worker keep running.
 */
final class PamTransport implements Transport
{
    public static function available(): bool
    {
        return class_exists(\Pam\Http\Client::class);
    }

    public static function insideRequestFiber(): bool
    {
        return class_exists(\Pam\Async\NativeOperation::class)
            && \Pam\Async\NativeOperation::available();
    }

    public function request(
        string $method,
        string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxResponseBytes,
    ): Response {
        try {
            $response = (new \Pam\Http\Client(
                timeout: $timeout,
                maxResponseBytes: $maxResponseBytes,
                maxRedirects: 0,
            ))->request($method, $url, $headers, $body);
        } catch (\Throwable $error) {
            throw new TransportException('Bot API request failed: ' . $error->getMessage(), 0, $error);
        }

        return new Response($response->status, $response->body);
    }
}
