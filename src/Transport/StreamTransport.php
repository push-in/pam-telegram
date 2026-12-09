<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

use Pam\Telegram\Exception\TransportException;

/** Dependency-free fallback using PHP's https stream wrapper. */
final class StreamTransport implements Transport
{
    public function request(
        string $method,
        #[\SensitiveParameter] string $url,
        array $headers,
        string $body,
        float $timeout,
        int $maxResponseBytes,
    ): Response {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $lines),
                'content' => $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        // The URL carries the bot token, and fopen() warns with it: even under @, an
        // application error handler would get the warning. Nothing outside sees it.
        set_error_handler(static fn (): bool => true);
        try {
            $stream = fopen($url, 'rb', false, $context);
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            throw new TransportException('Bot API request failed.');
        }
        try {
            $meta = stream_get_meta_data($stream);
            $contents = stream_get_contents($stream, $maxResponseBytes + 1);
            if ($contents === false) {
                throw new TransportException('Bot API response could not be read.');
            }
            if (strlen($contents) > $maxResponseBytes) {
                throw new TransportException('Bot API response exceeded the size limit.');
            }
        } finally {
            fclose($stream);
        }

        $status = 0;
        foreach ((array) ($meta['wrapper_data'] ?? []) as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }

        return new Response($status, $contents);
    }
}
