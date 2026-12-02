<?php

declare(strict_types=1);

namespace Pam\Telegram\Session;

interface SessionStore
{
    /** @return array<string, mixed>|null */
    public function read(string $key): ?array;

    /** @param array<string, mixed> $data */
    public function write(string $key, array $data): void;

    public function delete(string $key): void;
}
