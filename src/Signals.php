<?php

declare(strict_types=1);

namespace Pam\Telegram;

/** @internal */
final class Signals
{
    /** SAPIs that own the process and its terminal, so trapping Ctrl+C is safe. PAM scripts run as `embed`. */
    private const SAPIS = ['cli', 'phpdbg', 'embed', 'micro'];

    /**
     * Calls $handler on SIGINT or SIGTERM until the returned closure is called.
     *
     * Uses the PAM runtime's signal watchers (`Pam\Async\onSignal()`) when they exist and pcntl on plain
     * PHP. Does nothing inside a PAM request (the server owns its signals), under PHP-FPM or without pcntl.
     * The returned closure restores the previous handlers and may be called more than once.
     *
     * @param \Closure(int): void $handler receives the signal number
     * @return \Closure(): void
     */
    public static function trap(\Closure $handler): \Closure
    {
        $none = static function (): void {
        };
        if (
            !in_array(PHP_SAPI, self::SAPIS, true)
            || !\function_exists('pcntl_signal')
            || !\function_exists('pcntl_async_signals')
            || Transport\PamTransport::insideRequestFiber()
        ) {
            return $none;
        }
        $signals = [SIGINT, SIGTERM];

        return self::trapWithRuntime($signals, $handler) ?? self::trapWithPcntl($signals, $handler);
    }

    /**
     * @param list<int> $signals
     * @param \Closure(int): void $handler
     * @return ?\Closure(): void null when the PAM runtime signal API is unavailable
     */
    private static function trapWithRuntime(array $signals, \Closure $handler): ?\Closure
    {
        if (!\function_exists('Pam\Async\onSignal')) {
            return null;
        }
        /** @var list<\Pam\Async\SignalWatcher> $watchers */
        $watchers = [];
        $restore = static function () use (&$watchers): void {
            while (($watcher = array_pop($watchers)) !== null) {
                $watcher->cancel();
            }
        };
        try {
            foreach ($signals as $signal) {
                $watchers[] = \Pam\Async\onSignal($signal, static function () use ($handler, $signal): void {
                    $handler($signal);
                });
            }
        } catch (\Throwable) {
            $restore();

            return null;
        }

        return $restore;
    }

    /**
     * @param list<int> $signals
     * @param \Closure(int): void $handler
     * @return \Closure(): void
     */
    private static function trapWithPcntl(array $signals, \Closure $handler): \Closure
    {
        $async = pcntl_async_signals(true);
        $previous = [];
        foreach ($signals as $signal) {
            $previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function () use ($handler, $signal): void {
                $handler($signal);
            });
        }

        return static function () use (&$previous, $async): void {
            if ($previous === []) {
                return;
            }
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            $previous = [];
            pcntl_async_signals($async);
        };
    }
}
