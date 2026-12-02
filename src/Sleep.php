<?php

declare(strict_types=1);

namespace Pam\Telegram;

/** @internal */
final class Sleep
{
    /**
     * Inside PAM the wait yields the Fiber to the event loop; elsewhere it is usleep().
     *
     * @return \Closure(float): void
     */
    public static function default(): \Closure
    {
        return static function (float $seconds): void {
            if ($seconds <= 0) {
                return;
            }
            if (\function_exists('Pam\Async\delay') && Transport\PamTransport::insideRequestFiber()) {
                \Pam\Async\delay($seconds);

                return;
            }
            usleep((int) round($seconds * 1_000_000));
        };
    }
}
