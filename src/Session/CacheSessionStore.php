<?php

declare(strict_types=1);

namespace Pam\Telegram\Session;

use Psr\SimpleCache\CacheInterface;

/** Sessions in any PSR-16 cache (Laravel, Symfony, Nimbus…), shared by every worker. */
final class CacheSessionStore implements SessionStore
{
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly string $prefix = 'pam_telegram.session.',
        private readonly ?int $ttl = 86_400,
    ) {
    }

    public function read(string $key): ?array
    {
        $value = $this->cache->get($this->key($key));
        if (!is_array($value)) {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    public function write(string $key, array $data): void
    {
        $this->cache->set($this->key($key), $data, $this->ttl);
    }

    public function delete(string $key): void
    {
        $this->cache->delete($this->key($key));
    }

    /** PSR-16 reserves {}()/\@: so keys are hashed. */
    private function key(string $key): string
    {
        return $this->prefix . hash('xxh128', $key);
    }
}
