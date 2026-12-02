<?php

declare(strict_types=1);

namespace Pam\Telegram\Transport;

final readonly class Response
{
    public function __construct(
        public int $status,
        public string $body,
    ) {
    }
}
