<?php

declare(strict_types=1);

namespace Pam\Telegram\Exception;

/** The Bot API answered `ok: false`. */
final class TelegramException extends \RuntimeException
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public readonly string $method,
        public readonly int $errorCode,
        public readonly string $description,
        public readonly array $parameters = [],
    ) {
        parent::__construct("Telegram {$method} failed ({$errorCode}): {$description}", $errorCode);
    }

    /** @param array<mixed> $response */
    public static function fromResponse(string $method, array $response, int $httpStatus): self
    {
        $parameters = is_array($response['parameters'] ?? null) ? $response['parameters'] : [];

        /** @var array<string, mixed> $parameters */
        return new self(
            $method,
            is_int($response['error_code'] ?? null) ? $response['error_code'] : $httpStatus,
            is_string($response['description'] ?? null) ? $response['description'] : 'Unknown error',
            $parameters,
        );
    }

    /** Seconds Telegram asked us to wait (HTTP 429), if any. */
    public function retryAfter(): ?int
    {
        $value = $this->parameters['retry_after'] ?? null;

        return is_int($value) && $value >= 0 ? $value : null;
    }

    /** New supergroup id when a group was upgraded, if any. */
    public function migrateToChatId(): ?int
    {
        $value = $this->parameters['migrate_to_chat_id'] ?? null;

        return is_int($value) ? $value : null;
    }
}
