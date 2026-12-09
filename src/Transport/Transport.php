<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

use Pam\Telegram\Exception\TransportException;

/**
 * Sends one HTTP request to the Bot API. Implementations never follow redirects and must not
 * put the request URL (which carries the bot token) in errors: mark $url #[\SensitiveParameter]
 * (the attribute here does not carry over to an implementation) and do not wrap an exception
 * whose message or trace holds it.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     *
     * @throws TransportException
     */
    public function request(
        string $method,
        #[\SensitiveParameter] string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxResponseBytes,
    ): Response;
}
