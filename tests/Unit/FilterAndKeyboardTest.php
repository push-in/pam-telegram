<?php

declare(strict_types=1);

namespace Pam\Telegram\Tests\Unit;

use Pam\Telegram\Filter;
use Pam\Telegram\Format;
use Pam\Telegram\Keyboard\InlineKeyboard;
use Pam\Telegram\Keyboard\Keyboard;
use PHPUnit\Framework\TestCase;

final class FilterAndKeyboardTest extends TestCase
{
    public function testFilterQueries(): void
    {
        $photo = ['update_id' => 1, 'channel_post' => ['photo' => [['file_id' => 'x']], 'caption' => 'hi']];
        $link = ['update_id' => 2, 'message' => ['text' => 'veja https://x.y', 'entities' => [['type' => 'url', 'offset' => 5, 'length' => 9]]]];
        $button = ['update_id' => 3, 'callback_query' => ['id' => '1', 'data' => 'ok']];

        self::assertTrue(Filter::matches($photo, ':photo'));
        self::assertFalse(Filter::matches($photo, 'message:photo'));
        self::assertTrue(Filter::matches($photo, 'channel_post'));
        self::assertTrue(Filter::matches($link, 'message:entities:url'));
        self::assertFalse(Filter::matches($link, 'message:entities:mention'));
        self::assertTrue(Filter::matches($button, 'callback_query:data'));
        self::assertFalse(Filter::matches($button, 'message'));
    }

    public function testKeyboards(): void
    {
        self::assertSame(
            ['inline_keyboard' => [
                [['text' => 'Yes', 'callback_data' => 'y'], ['text' => 'No', 'callback_data' => 'n']],
                [['text' => 'Site', 'url' => 'https://example.com']],
            ]],
            InlineKeyboard::make()->text('Yes', 'y')->text('No', 'n')->row()->url('Site', 'https://example.com')->jsonSerialize(),
        );
        self::assertSame(
            ['keyboard' => [[['text' => 'Balance']], [['text' => 'Phone', 'request_contact' => true]]], 'resize_keyboard' => true],
            Keyboard::make()->text('Balance')->row()->requestContact('Phone')->resized()->jsonSerialize(),
        );
        self::assertSame(['force_reply' => true], Keyboard::forceReply());

        $this->expectException(\InvalidArgumentException::class);
        InlineKeyboard::make()->text('x', str_repeat('a', 65));
    }

    public function testFormatEscaping(): void
    {
        self::assertSame('&lt;b&gt;Tom &amp; Jerry&lt;/b&gt;', Format::html('<b>Tom & Jerry</b>'));
        self::assertSame('$1,000\.00 \(paid\)\!', Format::markdownV2('$1,000.00 (paid)!'));
    }
}
