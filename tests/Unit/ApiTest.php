<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Unit;

use Pam\Telegram\Api;
use Pam\Telegram\Exception\TelegramException;
use Pam\Telegram\Exception\TransportException;
use Pam\Telegram\InputFile;
use Pam\Telegram\Keyboard\InlineKeyboard;
use Pam\Telegram\RateLimiter;
use Pam\Telegram\Tests\Support\FakeTransport;
use Pam\Telegram\Transport\AutoTransport;
use Pam\Telegram\Transport\CurlTransport;
use Pam\Telegram\Transport\PamTransport;
use Pam\Telegram\Transport\StreamTransport;
use Pam\Telegram\Transport\Transport;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    public function testSendsJsonAndReturnsResult(): void
    {
        $transport = (new FakeTransport())->ok(['message_id' => 7]);
        $api = new Api(self::TOKEN, $transport);

        $result = $api->sendMessage(chat_id: 42, text: 'Hello', reply_markup: InlineKeyboard::make()->text('Yes', 'yes'), parse_mode: null);

        self::assertSame(['message_id' => 7], $result);
        self::assertSame('https://api.telegram.org/bot' . self::TOKEN . '/sendMessage', $transport->requests[0]['url']);
        self::assertSame('application/json', $transport->requests[0]['headers']['content-type']);
        self::assertSame([
            'chat_id' => 42,
            'text' => 'Hello',
            'reply_markup' => ['inline_keyboard' => [[['text' => 'Yes', 'callback_data' => 'yes']]]],
        ], $transport->params());
    }

    public function testArrayArgumentAndCallAreEquivalent(): void
    {
        $transport = new FakeTransport();
        $api = new Api(self::TOKEN, $transport);
        $api->getChat(['chat_id' => 1]);
        $api->call('getChat', ['chat_id' => 1]);

        self::assertSame($transport->requests[0]['body'], $transport->requests[1]['body']);
    }

    public function testPositionalArgumentsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Api(self::TOKEN, new FakeTransport()))->sendMessage(42, 'hi');
    }

    public function testInvalidMethodAndTokenAreRejected(): void
    {
        try {
            (new Api(self::TOKEN, new FakeTransport()))->call('../getMe');
            self::fail('Expected an invalid method error.');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        new Api('not-a-token', new FakeTransport());
    }

    public function testErrorBecomesTelegramException(): void
    {
        $transport = (new FakeTransport())->error(400, 'Bad Request: chat not found');
        try {
            (new Api(self::TOKEN, $transport))->sendMessage(chat_id: 1, text: 'x');
            self::fail('Expected TelegramException.');
        } catch (TelegramException $error) {
            self::assertSame(400, $error->errorCode);
            self::assertSame('sendMessage', $error->method);
            self::assertStringContainsString('chat not found', $error->getMessage());
        }
    }

    public function testRetriesFloodControl(): void
    {
        $slept = [];
        $transport = (new FakeTransport())->error(429, 'Too Many Requests', ['retry_after' => 3])->ok('done');
        $api = new Api(self::TOKEN, $transport, sleep: static function (float $s) use (&$slept): void {
            $slept[] = $s;
        });

        self::assertSame('done', $api->call('sendMessage', ['chat_id' => 1, 'text' => 'x']));
        self::assertSame([3.0], $slept);
        self::assertCount(2, $transport->requests);
    }

    public function testDoesNotWaitLongerThanAllowed(): void
    {
        $transport = (new FakeTransport())->error(429, 'Too Many Requests', ['retry_after' => 600]);
        $api = new Api(self::TOKEN, $transport, maxRetryAfter: 60, sleep: static fn (float $s) => null);

        try {
            $api->call('sendMessage');
            self::fail('Expected TelegramException.');
        } catch (TelegramException $error) {
            self::assertSame(600, $error->retryAfter());
            self::assertCount(1, $transport->requests);
        }
    }

    public function testTransportErrorsNeverLeakTheToken(): void
    {
        $transport = (new FakeTransport())->raw(new TransportException('failed https://x/bot' . self::TOKEN . '/getMe'));
        try {
            (new Api(self::TOKEN, $transport))->getMe();
            self::fail('Expected TransportException.');
        } catch (TransportException $error) {
            self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
            self::assertNull($error->getPrevious());
        }
        self::assertStringNotContainsString(self::TOKEN, print_r(new Api(self::TOKEN, $transport), true));
    }

    public function testTokenStaysOutOfExceptionTraces(): void
    {
        // PHP keeps the arguments of every frame unless zend.exception_ignore_args is on
        // (PAM leaves it off), and error reporters such as Sentry send them.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach ([
                new TransportException('failed https://x/bot' . self::TOKEN . '/sendMessage'),
                new \RuntimeException('custom transport: https://x/bot' . self::TOKEN . '/sendMessage'),
                new \TypeError('a transport bug'),
            ] as $thrown) {
                $transport = (new FakeTransport())->raw($thrown);
                try {
                    (new Api(self::TOKEN, $transport))->sendMessage(chat_id: 1, text: 'hi');
                    self::fail('Expected TransportException for ' . $thrown::class);
                } catch (TransportException $error) {
                    self::assertStringNotContainsString(self::TOKEN, $error->getMessage(), $thrown::class);
                    self::assertNull($error->getPrevious());
                    $arguments = self::traceArguments($error);
                    self::assertStringContainsString('sendMessage', $arguments, 'the trace keeps arguments');
                    self::assertStringNotContainsString(self::TOKEN, $arguments, $thrown::class);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
        }
    }

    public function testRuntimeCancellationReachesTheRequest(): void
    {
        // PAM throws it into a request whose client left; turning it into a TransportException
        // would let the handler go on as if the Bot API had failed.
        require_once __DIR__ . '/../Support/fake-pam-cancellation.php';
        $cancelled = new \Pam\Http\RequestCancelled('HTTP dispatch 1 was cancelled.');
        $transport = (new FakeTransport())->raw($cancelled);

        try {
            (new Api(self::TOKEN, $transport))->getMe();
            self::fail('Expected the cancellation.');
        } catch (\Pam\Http\RequestCancelled $error) {
            self::assertSame($cancelled, $error);
        }
    }

    public function testTransportsMarkTheUrlSensitive(): void
    {
        foreach ([
            [Api::class, 'send'],
            [Transport::class, 'request'],
            [AutoTransport::class, 'request'],
            [CurlTransport::class, 'request'],
            [PamTransport::class, 'request'],
            [StreamTransport::class, 'request'],
        ] as [$class, $method]) {
            $url = (new \ReflectionMethod($class, $method))->getParameters()[1];
            self::assertSame('url', $url->getName());
            self::assertNotSame([], $url->getAttributes(\SensitiveParameter::class), "{$class}::{$method}()");
        }
    }

    public function testStreamTransportKeepsTheUrlFromErrorHandlers(): void
    {
        // fopen() warns with the URL even under @, and an application error handler still gets it.
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        try {
            (new StreamTransport())->request('GET', 'http://127.0.0.1:1/bot' . self::TOKEN . '/getMe', [], '', 2.0, 1024);
            self::fail('Expected TransportException.');
        } catch (TransportException $error) {
            self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertStringNotContainsString(self::TOKEN, implode("\n", $seen));
        self::assertStringNotContainsString(self::TOKEN, (string) (error_get_last()['message'] ?? ''));
    }

    public function testInvalidResponseIsTransportError(): void
    {
        $transport = (new FakeTransport())->raw(new \Pam\Telegram\Transport\Response(502, '<html>Bad gateway</html>'));
        $this->expectException(TransportException::class);
        (new Api(self::TOKEN, $transport))->getMe();
    }

    public function testUploadsUseMultipartWithAttachReferences(): void
    {
        $transport = new FakeTransport();
        $api = new Api(self::TOKEN, $transport);

        $api->sendPhoto(chat_id: 5, photo: InputFile::fromContents('JPEGDATA', 'a.jpg'), has_spoiler: true);
        $request = $transport->requests[0];
        self::assertStringStartsWith('multipart/form-data; boundary=', $request['headers']['content-type']);
        self::assertStringContainsString("name=\"chat_id\"\r\n\r\n5\r\n", $request['body']);
        self::assertStringContainsString("name=\"has_spoiler\"\r\n\r\ntrue\r\n", $request['body']);
        self::assertStringContainsString("name=\"photo\"; filename=\"a.jpg\"", $request['body']);
        self::assertStringContainsString("JPEGDATA\r\n", $request['body']);

        $api->sendMediaGroup(chat_id: 5, media: [
            ['type' => 'photo', 'media' => InputFile::fromContents('ONE', 'one.jpg')],
            ['type' => 'photo', 'media' => 'existing-file-id'],
        ]);
        $body = $transport->requests[1]['body'];
        self::assertStringContainsString('"media":"attach://file0"', $body);
        self::assertStringContainsString('"media":"existing-file-id"', $body);
        self::assertStringContainsString("name=\"file0\"; filename=\"one.jpg\"", $body);
    }

    public function testDownloadsFiles(): void
    {
        $transport = (new FakeTransport())
            ->ok(['file_id' => 'x', 'file_path' => 'photos/file_1.jpg'])
            ->raw(new \Pam\Telegram\Transport\Response(200, 'BYTES'));

        self::assertSame('BYTES', (new Api(self::TOKEN, $transport))->download('x'));
        self::assertSame('GET', $transport->requests[1]['method']);
        self::assertSame('https://api.telegram.org/file/bot' . self::TOKEN . '/photos/file_1.jpg', $transport->requests[1]['url']);
    }

    public function testRateLimiterSpacesMessagesPerChat(): void
    {
        $now = 100.0;
        $slept = [];
        $limiter = new RateLimiter(
            perSecond: 30,
            now: static function () use (&$now): float {
                return $now;
            },
            sleep: static function (float $s) use (&$now, &$slept): void {
                $slept[] = round($s, 3);
                $now += $s;
            },
        );

        $limiter->throttle('sendMessage', ['chat_id' => 1]);
        $limiter->throttle('sendMessage', ['chat_id' => 1]);
        $limiter->throttle('sendMessage', ['chat_id' => -100]);
        $limiter->throttle('sendMessage', ['chat_id' => -100]);
        $limiter->throttle('getMe', []);

        self::assertSame([1.0, 0.033, 3.0], $slept);
    }

    /** Every string argument of every frame, as an error reporter would send them. */
    private static function traceArguments(\Throwable $error): string
    {
        $strings = [];
        $walk = static function (mixed $value) use (&$walk, &$strings): void {
            if (is_string($value)) {
                $strings[] = $value;
            } elseif (is_array($value)) {
                foreach ($value as $item) {
                    $walk($item);
                }
            }
        };
        foreach ($error->getTrace() as $frame) {
            $walk($frame['args'] ?? []);
        }

        return implode("\n", $strings);
    }
}
