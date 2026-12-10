<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * One incoming update plus shortcuts to answer it.
 */
final class Context
{
    /**
     * Per-chat session. Change it freely; it is saved after the update is handled.
     *
     * @var array<string, mixed>
     */
    public array $session = [];

    /**
     * Command arguments, hears()/callbackQuery() match (string or regex groups).
     *
     * @var string|array<int|string, string>|null
     */
    public string|array|null $match = null;

    /** The running scene step, inside a scene. */
    public ?Scene $scene = null;

    /** @param array<string, mixed> $update */
    public function __construct(
        public readonly array $update,
        public readonly Api $api,
        public readonly Bot $bot,
    ) {
    }

    public function updateId(): int
    {
        $id = $this->update['update_id'] ?? 0;

        return is_int($id) ? $id : 0;
    }

    /** Update kind: message, callback_query, inline_query, my_chat_member… */
    public function type(): ?string
    {
        foreach ($this->update as $key => $value) {
            if ($key !== 'update_id' && is_array($value)) {
                return (string) $key;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null The update payload, whatever its type. */
    public function payload(): ?array
    {
        $type = $this->type();

        return $type === null ? null : self::arrayOrNull($this->update[$type]);
    }

    /** @return array<string, mixed>|null Message, edited message, channel post or business message. */
    public function message(): ?array
    {
        foreach (Filter::MESSAGE_LIKE as $type) {
            $message = self::arrayOrNull($this->update[$type] ?? null);
            if ($message !== null) {
                return $message;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function callbackQuery(): ?array
    {
        return self::arrayOrNull($this->update['callback_query'] ?? null);
    }

    /** @return array<string, mixed>|null */
    public function inlineQuery(): ?array
    {
        return self::arrayOrNull($this->update['inline_query'] ?? null);
    }

    /** @return array<string, mixed>|null The user behind the update. */
    public function from(): ?array
    {
        return self::arrayOrNull($this->payload()['from'] ?? null);
    }

    /** @return array<string, mixed>|null */
    public function chat(): ?array
    {
        $payload = $this->payload() ?? [];
        $chat = self::arrayOrNull($payload['chat'] ?? null);
        if ($chat !== null) {
            return $chat;
        }
        $message = self::arrayOrNull($payload['message'] ?? null);

        return self::arrayOrNull($message['chat'] ?? null);
    }

    public function chatId(): ?int
    {
        $id = $this->chat()['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    public function userId(): ?int
    {
        $id = $this->from()['id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Who sent the update: the chat a message was sent on behalf of (`sender_chat`: a channel,
     * or the group itself for an anonymous admin), otherwise the user (`from`). Messages sent
     * "as a channel" all carry the same `from` (Telegram's `Channel_Bot`), so `userId()` does
     * not tell their senders apart. Chat ids are negative and user ids positive.
     */
    public function senderId(): ?int
    {
        $senderChat = self::arrayOrNull($this->payload()['sender_chat'] ?? null);
        if ($senderChat !== null) {
            $id = $senderChat['id'] ?? null;

            return is_int($id) ? $id : null;
        }

        return $this->userId();
    }

    /** Message text or media caption. */
    public function text(): ?string
    {
        $message = $this->message();
        $text = $message['text'] ?? $message['caption'] ?? null;

        return is_string($text) ? $text : null;
    }

    public function callbackData(): ?string
    {
        $data = $this->callbackQuery()['data'] ?? null;

        return is_string($data) ? $data : null;
    }

    /**
     * The leading bot command of the message, if any.
     *
     * @return array{name: string, args: string, mention: ?string}|null
     */
    public function command(): ?array
    {
        $message = $this->message();
        $text = $message['text'] ?? null;
        $entities = $message['entities'] ?? null;
        $entity = is_array($entities) ? ($entities[0] ?? null) : null;
        if (
            !is_string($text)
            || !is_array($entity)
            || ($entity['type'] ?? null) !== 'bot_command'
            || ($entity['offset'] ?? null) !== 0
            || !is_int($entity['length'] ?? null)
        ) {
            return null;
        }
        // Commands are ASCII, so the UTF-16 length equals the byte length.
        $raw = substr($text, 1, $entity['length'] - 1);
        [$name, $mention] = array_pad(explode('@', $raw, 2), 2, null);

        return [
            'name' => strtolower((string) $name),
            'args' => trim(substr($text, $entity['length'])),
            'mention' => $mention,
        ];
    }

    /**
     * Sends a message to the current chat (same forum topic or business connection).
     *
     * @param array<string, mixed> $extra parse_mode, reply_markup, …
     */
    public function reply(string $text, array $extra = []): mixed
    {
        return $this->api->call('sendMessage', $this->target() + ['text' => $text] + $extra);
    }

    /** @param array<string, mixed> $extra */
    public function replyWithPhoto(InputFile|string $photo, array $extra = []): mixed
    {
        return $this->api->call('sendPhoto', $this->target() + ['photo' => $photo] + $extra);
    }

    /** @param array<string, mixed> $extra */
    public function replyWithDocument(InputFile|string $document, array $extra = []): mixed
    {
        return $this->api->call('sendDocument', $this->target() + ['document' => $document] + $extra);
    }

    /** Shows "typing…" (or another chat action) for up to 5 seconds. */
    public function typing(string $action = 'typing'): mixed
    {
        return $this->api->call('sendChatAction', $this->target() + ['action' => $action]);
    }

    /**
     * Answers the button press (removes the loading spinner). Call it for every callback query.
     *
     * @param array<string, mixed> $extra
     */
    public function answer(?string $text = null, bool $alert = false, array $extra = []): mixed
    {
        $query = $this->callbackQuery() ?? throw new \LogicException('This update is not a callback query.');

        return $this->api->call('answerCallbackQuery', [
            'callback_query_id' => $query['id'] ?? null,
            'text' => $text,
            'show_alert' => $alert ?: null,
        ] + $extra);
    }

    /**
     * Edits the text of the message the pressed button belongs to.
     *
     * @param array<string, mixed> $extra
     */
    public function edit(string $text, array $extra = []): mixed
    {
        return $this->api->call('editMessageText', $this->messageReference() + ['text' => $text] + $extra);
    }

    /** @param array<string, mixed>|\JsonSerializable|null $markup */
    public function editMarkup(array|\JsonSerializable|null $markup): mixed
    {
        return $this->api->call('editMessageReplyMarkup', $this->messageReference() + ['reply_markup' => $markup]);
    }

    /** Deletes the message (or the message of the pressed button). */
    public function delete(): mixed
    {
        $reference = $this->messageReference();
        if (!isset($reference['message_id'])) {
            throw new \LogicException('Inline messages cannot be deleted.');
        }

        return $this->api->call('deleteMessage', $reference);
    }

    /**
     * Enters a scene. It belongs to the member who sent this update: in a group, other members'
     * updates go to the handlers, unless $shared lets anyone in the chat drive it.
     *
     * @param array<string, mixed> $data Initial scene data.
     */
    public function enter(string $scene, array $data = [], bool $shared = false): void
    {
        $this->bot->enterScene($this, $scene, $data, $shared);
    }

    public function leave(): void
    {
        unset($this->session[Bot::SCENE_KEY]);
        $this->scene?->leave();
    }

    /** @return array<string, mixed> */
    private function target(): array
    {
        $chatId = $this->chatId() ?? throw new \LogicException('This update has no chat to reply to.');
        $message = $this->message() ?? self::arrayOrNull($this->callbackQuery()['message'] ?? null) ?? [];
        $target = ['chat_id' => $chatId];
        if (($message['is_topic_message'] ?? false) === true && is_int($message['message_thread_id'] ?? null)) {
            $target['message_thread_id'] = $message['message_thread_id'];
        }
        if (is_string($message['business_connection_id'] ?? null)) {
            $target['business_connection_id'] = $message['business_connection_id'];
        }

        return $target;
    }

    /** @return array<string, mixed> */
    private function messageReference(): array
    {
        $query = $this->callbackQuery();
        if (is_string($query['inline_message_id'] ?? null)) {
            return ['inline_message_id' => $query['inline_message_id']];
        }
        $message = self::arrayOrNull($query['message'] ?? null) ?? $this->message();
        $chatId = self::arrayOrNull($message['chat'] ?? null)['id'] ?? null;
        $messageId = $message['message_id'] ?? null;
        if (!is_int($chatId) || !is_int($messageId)) {
            throw new \LogicException('This update has no message to change.');
        }

        return ['chat_id' => $chatId, 'message_id' => $messageId];
    }

    /** @return array<string, mixed>|null */
    private static function arrayOrNull(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
