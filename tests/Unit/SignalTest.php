<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Unit;

use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\Tests\Support\FakeRuntimeSignals;
use Pam\Telegram\Tests\Support\FakeTransport;
use Pam\Telegram\Transport\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
final class SignalTest extends TestCase
{
    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    #[RequiresPhpExtension('posix')]
    public function testSigintStopsPollingGracefullyOnPlainPhp(): void
    {
        $before = pcntl_signal_get_handler(SIGINT);
        $transport = (new FakeTransport())
            ->ok(true)
            ->during(static function (): Response {
                // Ctrl+C while the long poll is in flight.
                posix_kill(posix_getpid(), SIGINT);

                return self::updates(['one', 'two']);
            })
            ->raw(self::updates(['never']));
        $bot = new Bot(self::TOKEN, $transport, sleep: static fn (float $s) => null);
        $texts = [];
        $handlerDuringRun = null;
        $bot->on('message', function (Context $ctx) use (&$texts, &$handlerDuringRun): void {
            $texts[] = $ctx->text();
            $handlerDuringRun = pcntl_signal_get_handler(SIGINT);
        });

        $bot->run(timeout: 1);

        self::assertSame(['one'], $texts, 'polling stops after the update being handled');
        self::assertSame(['deleteWebhook', 'getUpdates', 'getUpdates'], $transport->methods());
        self::assertSame(['offset' => 2, 'limit' => 1, 'timeout' => 0], $transport->params(), 'handled updates are confirmed');
        self::assertSame($before, $handlerDuringRun, 'the first Ctrl+C gives SIGINT back, so a second one quits at once');
        self::assertSame($before, pcntl_signal_get_handler(SIGINT));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUsesThePamRuntimeSignalApiWhenAvailable(): void
    {
        FakeRuntimeSignals::install();
        $sigtermBefore = pcntl_signal_get_handler(SIGTERM);
        $transport = (new FakeTransport())
            ->ok(true)
            ->during(static function (): Response {
                self::assertSame([SIGINT, SIGTERM], FakeRuntimeSignals::$registered);
                self::assertSame(SIG_DFL, pcntl_signal_get_handler(SIGTERM), 'no pcntl handler next to the runtime watcher');
                FakeRuntimeSignals::raise(SIGTERM);

                return self::updates(['one']);
            })
            ->raw(self::updates(['never']));
        $bot = new Bot(self::TOKEN, $transport, sleep: static fn (float $s) => null);
        $texts = [];
        $bot->on('message', function (Context $ctx) use (&$texts): void {
            $texts[] = $ctx->text();
        });

        $bot->run(timeout: 1);

        self::assertSame(['one'], $texts);
        self::assertSame(['deleteWebhook', 'getUpdates', 'getUpdates'], $transport->methods());
        self::assertSame(['offset' => 2, 'limit' => 1, 'timeout' => 0], $transport->params());
        self::assertSame([SIGTERM, SIGINT], FakeRuntimeSignals::$cancelled, 'watchers are cancelled on the first signal');
        self::assertSame([], FakeRuntimeSignals::$handlers);
        self::assertSame($sigtermBefore, pcntl_signal_get_handler(SIGTERM));
    }

    public function testStopWithoutSignalReleasesTheTrap(): void
    {
        $before = pcntl_signal_get_handler(SIGINT);
        $transport = (new FakeTransport())->ok(true)->ok([]);
        $bot = new Bot(self::TOKEN, $transport, sleep: static fn (float $s) => null);
        $polls = 0;

        $bot->run(timeout: 1, shouldStop: function () use (&$polls): bool {
            return $polls++ >= 1;
        });

        self::assertSame($before, pcntl_signal_get_handler(SIGINT));
        self::assertSame(['deleteWebhook', 'getUpdates'], $transport->methods());
    }

    /** @param list<string> $texts */
    private static function updates(array $texts): Response
    {
        $updates = [];
        foreach ($texts as $index => $text) {
            $updates[] = [
                'update_id' => $index + 1,
                'message' => [
                    'message_id' => $index + 1,
                    'date' => 0,
                    'chat' => ['id' => 10, 'type' => 'private'],
                    'from' => ['id' => 10, 'is_bot' => false, 'first_name' => 'Ada'],
                    'text' => $text,
                ],
            ];
        }

        return new Response(200, (string) json_encode(['ok' => true, 'result' => $updates]));
    }
}
