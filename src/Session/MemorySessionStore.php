<?php

declare(strict_types=1);

namespace Pam\Telegram\Session;

/**
 * Sessions kept in process memory, bounded by entry count and idle time.
 * Ideal for PAM and long-polling workers, where the process stays alive.
 * Under PHP-FPM every request starts empty: use CacheSessionStore there.
 */
final class MemorySessionStore implements SessionStore
{
    /** @var array<string, array{0: float, 1: array<string, mixed>}> */
    private array $entries = [];
    private readonly \Closure $now;

    public function __construct(
        private readonly int $maxEntries = 10_000,
        private readonly float $ttl = 86_400.0,
        ?\Closure $now = null,
    ) {
        if ($maxEntries < 1 || $ttl <= 0) {
            throw new \InvalidArgumentException('Session limits must be positive.');
        }
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function read(string $key): ?array
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            return null;
        }
        if ($entry[0] <= ($this->now)()) {
            unset($this->entries[$key]);

            return null;
        }

        return $entry[1];
    }

    public function write(string $key, array $data): void
    {
        // Re-insert so iteration order is least-recently-written first.
        unset($this->entries[$key]);
        $this->entries[$key] = [($this->now)() + $this->ttl, $data];
        while (count($this->entries) > $this->maxEntries) {
            unset($this->entries[array_key_first($this->entries)]);
        }
    }

    public function delete(string $key): void
    {
        unset($this->entries[$key]);
    }

    public function count(): int
    {
        return count($this->entries);
    }
}
