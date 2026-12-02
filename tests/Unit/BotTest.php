<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Unit;

use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\Scene;
use Pam\Telegram\Session\MemorySessionStore;
use Pam\Telegram\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class BotTest extends TestCase
{
    private const TOKEN = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    private FakeTransport $transport;
    private int $updateId = 0;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
    }

    public function testCommandWithArgumentsAndMention(): void
    {
        $bot = $this->bot(username: 'pushin_bot');
        $seen = [];
        $bot->command(['start', 'help'], function (Context $ctx) use (&$seen): void {
            $seen[] = $ctx->match;
        });

        $bot->handle($this->text('/start ref_42'));
        $bot->handle($this->text('/HELP@pushin_bot'));
        $bot->handle($this->text('/start@other_bot'));
        $bot->handle($this->text('start'));

        self::assertSame(['ref_42', ''], $seen);
        self::assertSame([], $this->transport->requests, 'username was given, getMe is not needed');
    }

    public function testMentionFetchesUsernameOnce(): void
    {
        $this->transport->ok(['username' => 'Pushin_Bot']);
        $bot = $this->bot();
        $count = 0;
        $bot->command('start', function () use (&$count): void {
            ++$count;
        });

        $bot->handle($this->text('/start@pushin_bot'));
        $bot->handle($this->text('/start@pushin_bot'));

        self::assertSame(2, $count);
        self::assertSame(['getMe'], $this->transport->methods());
    }

    public function testMiddlewareOrderAndStop(): void
    {
        $bot = $this->bot();
        $log = [];
        $bot->use(function (Context $ctx, \Closure $next) use (&$log): void {
            $log[] = 'before';
            $next();
            $log[] = 'after';
        });
        $bot->on('message:photo', function () use (&$log): void {
            $log[] = 'photo';
        });
        $bot->on(':text', function () use (&$log): void {
            $log[] = 'text';
        });
        $bot->on('message', function () use (&$log): void {
            $log[] = 'unreachable for text';
        });

        $bot->handle($this->text('oi'));

        self::assertSame(['before', 'text', 'after'], $log);
    }

    public function testHearsExactAndRegex(): void
    {
        $bot = $this->bot();
        $matches = [];
        $bot->hears('Saldo', function (Context $ctx) use (&$matches): void {
            $matches[] = $ctx->match;
        });
        $bot->hears('/^pix (\d+)$/i', function (Context $ctx) use (&$matches): void {
            $matches[] = $ctx->match;
        });

        $bot->handle($this->text('Saldo'));
        $bot->handle($this->text('PIX 150'));
        $bot->handle($this->text('saldo'));

        self::assertSame(['Saldo', ['PIX 150', '150']], $matches);
    }

    public function testCallbackQueryAnswerAndEdit(): void
    {
        $bot = $this->bot();
        $bot->callbackQuery('/^approve:(\d+)$/', function (Context $ctx): void {
            $ctx->answer('Aprovado');
            self::assertIsArray($ctx->match);
            $ctx->edit('Pedido ' . ($ctx->match[1] ?? '') . ' aprovado');
        });

        $bot->handle([
            'update_id' => 1,
            'callback_query' => [
                'id' => 'cb1',
                'from' => ['id' => 9],
                'data' => 'approve:77',
                'message' => ['message_id' => 3, 'chat' => ['id' => 9, 'type' => 'private'], 'text' => 'Pedido 77'],
            ],
        ]);

        self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->transport->methods());
        self::assertSame(['callback_query_id' => 'cb1', 'text' => 'Aprovado'], $this->transport->params(0));
        self::assertSame(['chat_id' => 9, 'message_id' => 3, 'text' => 'Pedido 77 aprovado'], $this->transport->params(1));
    }

    public function testReplyKeepsForumTopic(): void
    {
        $bot = $this->bot();
        $bot->on('message', fn (Context $ctx) => $ctx->reply('ok', ['parse_mode' => 'HTML']));

        $update = $this->text('oi', chatId: -1001);
        self::assertIsArray($update['message']);
        $update['message']['is_topic_message'] = true;
        $update['message']['message_thread_id'] = 12;
        $bot->handle($update);

        self::assertSame(
            ['chat_id' => -1001, 'message_thread_id' => 12, 'text' => 'ok', 'parse_mode' => 'HTML'],
            $this->transport->params(),
        );
    }

    public function testSessionPersistsPerChat(): void
    {
        $store = new MemorySessionStore();
        $bot = new Bot(self::TOKEN, $this->transport, sessions: $store);
        $bot->on('message', function (Context $ctx): void {
            $count = $ctx->session['count'] ?? 0;
            $ctx->session['count'] = (is_int($count) ? $count : 0) + 1;
        });

        $bot->handle($this->text('a', chatId: 1));
        $bot->handle($this->text('b', chatId: 1));
        $bot->handle($this->text('c', chatId: 2));

        self::assertSame(['count' => 2], $store->read('1'));
        self::assertSame(['count' => 1], $store->read('2'));
    }

    public function testMemorySessionStoreIsBounded(): void
    {
        $now = 0.0;
        $store = new MemorySessionStore(maxEntries: 2, ttl: 10, now: static function () use (&$now): float {
            return $now;
        });
        $store->write('a', ['v' => 1]);
        $store->write('b', ['v' => 2]);
        $store->write('a', ['v' => 3]);
        $store->write('c', ['v' => 4]);

        self::assertNull($store->read('b'), 'least recently written entry is evicted');
        self::assertSame(['v' => 3], $store->read('a'));
        $now = 11.0;
        self::assertNull($store->read('c'));
    }

    public function testWizardScene(): void
    {
        $bot = $this->bot();
        $result = null;
        $bot->scene(
            'saque',
            function (Context $ctx, Scene $scene): void {
                $ctx->reply('Qual valor?');
                $scene->next();
            },
            function (Context $ctx, Scene $scene): void {
                $value = (int) $ctx->text();
                if ($value <= 0) {
                    $ctx->reply('Valor inválido');

                    return;
                }
                $scene->data['valor'] = $value;
                $ctx->reply('Chave Pix?');
                $scene->next();
            },
            function (Context $ctx, Scene $scene) use (&$result): void {
                $result = $scene->data + ['chave' => $ctx->text()];
                $scene->leave();
            },
        );
        $bot->command('saque', fn (Context $ctx) => $ctx->enter('saque', ['origem' => 'cmd']));
        $outside = 0;
        $bot->on('message', function () use (&$outside): void {
            ++$outside;
        });

        $bot->handle($this->text('/saque'));
        $bot->handle($this->text('abc'));
        $bot->handle($this->text('150'));
        $bot->handle($this->text('chave@pix.com'));
        $bot->handle($this->text('depois'));

        self::assertSame(['origem' => 'cmd', 'valor' => 150, 'chave' => 'chave@pix.com'], $result);
        self::assertSame(1, $outside, 'only the update after the scene reaches the middleware');
        self::assertSame(['Qual valor?', 'Valor inválido', 'Chave Pix?'], array_map(
            fn (int $i): mixed => $this->transport->params($i)['text'] ?? null,
            [0, 1, 2],
        ));
    }

    public function testCancelLeavesSceneAndReachesHandler(): void
    {
        $bot = $this->bot();
        $bot->scene('s', fn (Context $ctx, Scene $scene) => null);
        $bot->command('go', fn (Context $ctx) => $ctx->enter('s'));
        $cancelled = false;
        $bot->command('cancel', function (Context $ctx) use (&$cancelled): void {
            $cancelled = !isset($ctx->session[Bot::SCENE_KEY]);
        });

        $bot->handle($this->text('/go'));
        $bot->handle($this->text('/cancel'));

        self::assertTrue($cancelled);
    }

    public function testErrorsGoToCatchHandler(): void
    {
        $bot = $this->bot();
        $bot->on('message', fn () => throw new \RuntimeException('boom'));
        $caught = null;
        $bot->catch(function (\Throwable $error, Context $ctx) use (&$caught): void {
            $caught = $error->getMessage() . '@' . $ctx->chatId();
        });

        $bot->handle($this->text('x', chatId: 5));

        self::assertSame('boom@5', $caught);
    }

    public function testWebhookChecksSecretAndBody(): void
    {
        $bot = $this->bot(secret: 'segredo_123');
        $handled = 0;
        $bot->on('message', function () use (&$handled): void {
            ++$handled;
        });
        $body = (string) json_encode($this->text('oi'));

        self::assertSame(401, $bot->handleWebhook($body, null));
        self::assertSame(401, $bot->handleWebhook($body, 'errado'));
        self::assertSame(400, $bot->handleWebhook('{nope', 'segredo_123'));
        self::assertSame(200, $bot->handleWebhook($body, 'segredo_123'));
        self::assertSame(1, $handled);
    }

    public function testWebhookSwallowsHandlerErrors(): void
    {
        $bot = $this->bot();
        $bot->on('message', fn () => throw new \RuntimeException('boom'));
        $log = ini_set('error_log', '/dev/null');

        self::assertSame(200, $bot->handleWebhook((string) json_encode($this->text('oi'))));
        ini_set('error_log', (string) $log);
    }

    public function testLongPollingAdvancesOffsetAndConfirmsOnStop(): void
    {
        $this->transport
            ->ok(true)
            ->ok([$this->text('one'), $this->text('two')])
            ->ok([]);
        $bot = $this->bot();
        $texts = [];
        $bot->on('message', function (Context $ctx) use (&$texts): void {
            $texts[] = $ctx->text();
        });
        $polls = 0;

        $bot->run(timeout: 1, shouldStop: function () use (&$polls): bool {
            return $polls++ >= 2;
        });

        self::assertSame(['one', 'two'], $texts);
        self::assertSame(['deleteWebhook', 'getUpdates', 'getUpdates', 'getUpdates'], $this->transport->methods());
        self::assertArrayNotHasKey('offset', $this->transport->params(1));
        self::assertSame($this->updateId + 1, $this->transport->params(2)['offset']);
        self::assertSame(['offset' => $this->updateId + 1, 'limit' => 1, 'timeout' => 0], $this->transport->params(3));
    }

    public function testPollingBacksOffOnNetworkErrors(): void
    {
        $slept = [];
        $this->transport
            ->ok(true)
            ->raw(new \Pam\Telegram\Exception\TransportException('down'))
            ->raw(new \Pam\Telegram\Exception\TransportException('down'))
            ->ok([]);
        $bot = new Bot(self::TOKEN, $this->transport, sleep: static function (float $s) use (&$slept): void {
            $slept[] = $s;
        });
        $polls = 0;
        $bot->run(timeout: 1, shouldStop: function () use (&$polls): bool {
            return $polls++ >= 3;
        });

        self::assertSame([1.0, 2.0], $slept);
    }

    private function bot(?string $username = null, ?string $secret = null): Bot
    {
        return new Bot(self::TOKEN, $this->transport, username: $username, webhookSecret: $secret, sleep: static fn (float $s) => null);
    }

    /** @return array<string, mixed> */
    private function text(string $text, int $chatId = 10): array
    {
        $message = [
            'message_id' => ++$this->updateId,
            'chat' => ['id' => $chatId, 'type' => $chatId > 0 ? 'private' : 'supergroup'],
            'from' => ['id' => 99, 'first_name' => 'Ana'],
            'text' => $text,
        ];
        if (preg_match('/^\/[A-Za-z0-9_]+(@\w+)?/', $text, $command) === 1) {
            $message['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen($command[0])]];
        }

        return ['update_id' => $this->updateId, 'message' => $message];
    }
}
