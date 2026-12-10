<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Unit;

use Pam\Telegram\Bot;
use Pam\Telegram\Context;
use Pam\Telegram\Scene;

/** Scene owner by sender (#358): inline buttons, a member next to a channel, edited messages. */
final class SceneSenderTest extends \PHPUnit\Framework\TestCase
{
    private int $u = 5000;

    /** @return array<string, mixed> */
    private function upd(string $kind, string $text, int $chatId, int $userId, ?int $senderChat = null): array
    {
        $m = ['message_id' => ++$this->u, 'date' => 1, 'chat' => ['id' => $chatId, 'type' => 'supergroup'], 'from' => ['id' => $userId, 'first_name' => 'A'], 'text' => $text];
        if ($senderChat !== null) {
            $m['sender_chat'] = ['id' => $senderChat, 'type' => 'channel', 'title' => 'C'];
        }
        if (str_starts_with($text, '/')) {
            $m['entities'] = [['type' => 'bot_command', 'offset' => 0, 'length' => strlen($text)]];
        }
        if ($kind === 'callback_query') {
            return ['update_id' => $this->u, 'callback_query' => ['id' => 'cb' . $this->u, 'from' => ['id' => $userId, 'first_name' => 'A'], 'chat_instance' => 'x', 'data' => $text, 'message' => $m]];
        }
        return ['update_id' => $this->u, $kind => $m];
    }

    /** @return array{\ArrayObject<int, string>} */
    private function scene(Bot $bot): array
    {
        /** @var \ArrayObject<int, string> $steps */
        $steps = new \ArrayObject();
        $bot->scene('poll', fn (Context $ctx, Scene $s) => $s->next(), function (Context $ctx, Scene $s) use ($steps): void {
            $data = $ctx->callbackQuery()['data'] ?? null;
            $steps[] = $ctx->type() . ':' . ($ctx->text() ?? (is_string($data) ? $data : '?'));
            $s->leave();
        });
        $bot->command('poll', fn (Context $ctx) => $ctx->enter('poll'));

        return [$steps];
    }

    private function newBot(): Bot
    {
        $t = new \Pam\Telegram\Tests\Support\FakeTransport();
        return new Bot('123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', $t, username: 'Qa_Bot', sleep: static fn (float $s) => null);
    }

    public function testPlainUserOwnerStillGetsCallbackQueries(): void
    {
        $bot = $this->newBot();
        [$steps] = $this->scene($bot);
        $bot->handle($this->upd('message', '/poll', -100, 42));
        $bot->handle($this->upd('callback_query', 'other-user-press', -100, 43));
        $bot->handle($this->upd('callback_query', 'owner-press', -100, 42));
        self::assertSame(['callback_query:owner-press'], $steps->getArrayCopy());
    }

    public function testPlainUserAndChannelSpeakerAreDifferentOwners(): void
    {
        $bot = $this->newBot();
        [$steps] = $this->scene($bot);
        $bot->handle($this->upd('message', '/poll', -100, 42));
        // The same human speaking as a channel is another sender.
        $bot->handle($this->upd('message', 'as-channel', -100, 136817688, -1009));
        $bot->handle($this->upd('message', 'as-user', -100, 42));
        self::assertSame(['message:as-user'], $steps->getArrayCopy());
    }

    public function testEditedMessageOfAnotherChannelDoesNotAnswer(): void
    {
        $bot = $this->newBot();
        [$steps] = $this->scene($bot);
        $bot->handle($this->upd('message', '/poll', -100, 136817688, -1001));
        $bot->handle($this->upd('edited_message', 'edit-by-Y', -100, 136817688, -1002));
        $bot->handle($this->upd('message', 'by-X', -100, 136817688, -1001));
        self::assertSame(['message:by-X'], $steps->getArrayCopy());
    }
}
