<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * Filter queries, as in grammY:
 *
 *   'message'                 any new message
 *   'message:text'            new message with text
 *   ':photo'                  photo in any message-like update (message, channel post, edits…)
 *   'callback_query:data'     button press
 *   'message:entities:url'    message containing a URL entity
 *
 * @internal
 */
final class Filter
{
    public const MESSAGE_LIKE = [
        'message',
        'edited_message',
        'channel_post',
        'edited_channel_post',
        'business_message',
        'edited_business_message',
    ];

    /** @param array<string, mixed> $update */
    public static function matches(array $update, string $query): bool
    {
        $parts = explode(':', $query, 3);
        $types = $parts[0] === '' ? self::MESSAGE_LIKE : [$parts[0]];

        foreach ($types as $type) {
            $payload = $update[$type] ?? null;
            if (!is_array($payload)) {
                continue;
            }
            if (!isset($parts[1]) || $parts[1] === '') {
                return true;
            }
            $field = $payload[$parts[1]] ?? null;
            if ($field === null || $field === false || $field === '' || $field === []) {
                continue;
            }
            if (!isset($parts[2])) {
                return true;
            }
            if (is_array($field)) {
                foreach ($field as $item) {
                    if (is_array($item) && ($item['type'] ?? null) === $parts[2]) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
