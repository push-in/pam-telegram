<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * Spaces outgoing messages to stay under Telegram's limits: about 30 messages
 * per second overall, 1 per second in a private chat and 20 per minute in a
 * group or channel. Use it for broadcasts; replies to a single user rarely need it.
 */
final class RateLimiter
{
    private const SEND_PREFIXES = ['send', 'copyMessage', 'forwardMessage'];

    private float $nextGlobal = 0.0;
    /** @var array<string, float> */
    private array $nextChat = [];
    private readonly \Closure $now;
    private readonly \Closure $sleep;

    public function __construct(
        private readonly float $perSecond = 30.0,
        private readonly float $privateChatInterval = 1.0,
        private readonly float $groupInterval = 3.0,
        private readonly int $maxTrackedChats = 10_000,
        ?\Closure $now = null,
        ?\Closure $sleep = null,
    ) {
        if ($perSecond <= 0 || $privateChatInterval < 0 || $groupInterval < 0 || $maxTrackedChats < 1) {
            throw new \InvalidArgumentException('Rate limiter settings must be positive.');
        }
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->sleep = $sleep ?? Sleep::default();
    }

    /** @param array<string, mixed> $params */
    public function throttle(string $method, array $params): void
    {
        if (!self::isSend($method)) {
            return;
        }
        $now = (float) ($this->now)();
        $start = max($now, $this->nextGlobal);

        $chat = $params['chat_id'] ?? null;
        $key = is_int($chat) || is_string($chat) ? (string) $chat : null;
        if ($key !== null) {
            $start = max($start, $this->nextChat[$key] ?? 0.0);
        }

        // Reserve the slot before waiting so concurrent Fibers queue correctly.
        $this->nextGlobal = $start + 1.0 / $this->perSecond;
        if ($key !== null) {
            unset($this->nextChat[$key]);
            $this->nextChat[$key] = $start + (self::isGroup($key) ? $this->groupInterval : $this->privateChatInterval);
            $this->prune($now);
        }

        if ($start > $now) {
            ($this->sleep)($start - $now);
        }
    }

    private function prune(float $now): void
    {
        if (count($this->nextChat) <= $this->maxTrackedChats) {
            return;
        }
        foreach ($this->nextChat as $key => $next) {
            if ($next <= $now) {
                unset($this->nextChat[$key]);
            }
        }
        while (count($this->nextChat) > $this->maxTrackedChats) {
            unset($this->nextChat[array_key_first($this->nextChat)]);
        }
    }

    private static function isSend(string $method): bool
    {
        foreach (self::SEND_PREFIXES as $prefix) {
            if (str_starts_with($method, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function isGroup(string $chat): bool
    {
        return str_starts_with($chat, '-') || str_starts_with($chat, '@');
    }
}
