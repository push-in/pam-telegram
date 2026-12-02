<?php

declare(strict_types=1);

namespace Pam\Telegram;

/** Escapes untrusted text before interpolating it into a formatted message. */
final class Format
{
    /** For parse_mode HTML. */
    public static function html(string $text): string
    {
        return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], $text);
    }

    /** For parse_mode MarkdownV2. */
    public static function markdownV2(string $text): string
    {
        return (string) preg_replace('/([_*\[\]()~`>#+\-=|{}.!\\\\])/', '\\\\$1', $text);
    }
}
