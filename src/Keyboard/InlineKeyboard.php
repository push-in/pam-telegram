<?php

declare(strict_types=1);

namespace Pam\Telegram\Keyboard;

/**
 * Buttons attached to a message.
 *
 *     InlineKeyboard::make()->text('Yes', 'yes')->text('No', 'no')->row()->url('Site', 'https://…')
 */
final class InlineKeyboard implements \JsonSerializable
{
    /** @var list<list<array<string, mixed>>> */
    private array $rows = [];
    /** @var list<array<string, mixed>> */
    private array $current = [];

    public static function make(): self
    {
        return new self();
    }

    /** Callback button; $data comes back in callback_query.data (max 64 bytes). */
    public function text(string $label, string $data): self
    {
        if ($data === '' || strlen($data) > 64) {
            throw new \InvalidArgumentException('Callback data must be 1-64 bytes.');
        }

        return $this->button(['text' => $label, 'callback_data' => $data]);
    }

    public function url(string $label, string $url): self
    {
        return $this->button(['text' => $label, 'url' => $url]);
    }

    /** Opens a Telegram Mini App. */
    public function webApp(string $label, string $url): self
    {
        return $this->button(['text' => $label, 'web_app' => ['url' => $url]]);
    }

    public function copyText(string $label, string $text): self
    {
        return $this->button(['text' => $label, 'copy_text' => ['text' => $text]]);
    }

    public function switchInline(string $label, string $query = ''): self
    {
        return $this->button(['text' => $label, 'switch_inline_query' => $query]);
    }

    /** Pay button; must be the first button of a sendInvoice keyboard. */
    public function pay(string $label): self
    {
        return $this->button(['text' => $label, 'pay' => true]);
    }

    /** @param array<string, mixed> $button Any InlineKeyboardButton. */
    public function button(array $button): self
    {
        $this->current[] = $button;

        return $this;
    }

    public function row(): self
    {
        if ($this->current !== []) {
            $this->rows[] = $this->current;
            $this->current = [];
        }

        return $this;
    }

    /** @return array{inline_keyboard: list<list<array<string, mixed>>>} */
    public function jsonSerialize(): array
    {
        $rows = $this->rows;
        if ($this->current !== []) {
            $rows[] = $this->current;
        }

        return ['inline_keyboard' => $rows];
    }
}
