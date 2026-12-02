<?php

declare(strict_types=1);

// Stand-in for the PAM runtime signal API (runtime/async.php), loaded only by separate-process tests.

namespace Pam\Async;

use Pam\Telegram\Tests\Support\FakeRuntimeSignals;

final class SignalWatcher
{
    public function __construct(public readonly int $signal)
    {
    }

    public function cancel(): void
    {
        if (isset(FakeRuntimeSignals::$handlers[$this->signal])) {
            unset(FakeRuntimeSignals::$handlers[$this->signal]);
            FakeRuntimeSignals::$cancelled[] = $this->signal;
        }
    }
}

function onSignal(int $signal, callable $handler): SignalWatcher
{
    FakeRuntimeSignals::$registered[] = $signal;
    FakeRuntimeSignals::$handlers[$signal] = \Closure::fromCallable($handler);

    return new SignalWatcher($signal);
}
