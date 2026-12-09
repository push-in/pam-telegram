<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

/**
 * The PAM runtime throws its cancellation into a request whose client disconnected, while the
 * request waits (here, on the Bot API). It must reach the runtime unchanged: wrapped in a
 * TransportException, the handler would go on as if the Bot API had failed.
 *
 * @internal
 */
final class RuntimeCancellation
{
    public static function matches(\Throwable $error): bool
    {
        // PAM 2.2.30 and later; 2.2.29 threw Pam\Internal\HttpRequestCancelled alone.
        return $error instanceof \Pam\Http\RequestCancelled || is_a($error, 'Pam\\Internal\\HttpRequestCancelled');
    }
}
