<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Support;

/** Records the watchers registered through the fake `Pam\Async\onSignal()` in fake-pam-signals.php. */
final class FakeRuntimeSignals
{
    /** @var array<int, \Closure> */
    public static array $handlers = [];
    /** @var list<int> */
    public static array $registered = [];
    /** @var list<int> */
    public static array $cancelled = [];

    /** Defines `Pam\Async\onSignal()`; call it only from a test that runs in a separate process. */
    public static function install(): void
    {
        require_once __DIR__.'/fake-pam-signals.php';
    }

    public static function raise(int $signal): void
    {
        $handler = self::$handlers[$signal] ?? throw new \LogicException("No watcher for signal {$signal}.");
        $handler($signal, []);
    }
}
