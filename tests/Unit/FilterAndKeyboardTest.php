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
        $photo = ['update_id' => 1, 'channel_post' => ['photo' => [['file_id' => 'x']], 'caption' => 'oi']];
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
                [['text' => 'Sim', 'callback_data' => 'y'], ['text' => 'Não', 'callback_data' => 'n']],
                [['text' => 'Site', 'url' => 'https://pushin.app']],
            ]],
            InlineKeyboard::make()->text('Sim', 'y')->text('Não', 'n')->row()->url('Site', 'https://pushin.app')->jsonSerialize(),
        );
        self::assertSame(
            ['keyboard' => [[['text' => 'Saldo']], [['text' => 'Telefone', 'request_contact' => true]]], 'resize_keyboard' => true],
            Keyboard::make()->text('Saldo')->row()->requestContact('Telefone')->resized()->jsonSerialize(),
        );
        self::assertSame(['force_reply' => true], Keyboard::forceReply());

        $this->expectException(\InvalidArgumentException::class);
        InlineKeyboard::make()->text('x', str_repeat('a', 65));
    }

    public function testFormatEscaping(): void
    {
        self::assertSame('&lt;b&gt;Tom &amp; Jerry&lt;/b&gt;', Format::html('<b>Tom & Jerry</b>'));
        self::assertSame('R$ 1\.000,00 \(pago\)\!', Format::markdownV2('R$ 1.000,00 (pago)!'));
    }
}
