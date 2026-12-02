<?php

declare(strict_types=1);

namespace Pam\Telegram\Keyboard;

/**
 * Custom reply keyboard shown in place of the user's keyboard.
 *
 *     Keyboard::make()->text('Saldo')->text('Extrato')->row()->requestContact('Enviar telefone')->resized()
 */
final class Keyboard implements \JsonSerializable
{
    /** @var list<list<array<string, mixed>>> */
    private array $rows = [];
    /** @var list<array<string, mixed>> */
    private array $current = [];
    /** @var array<string, mixed> */
    private array $options = [];

    public static function make(): self
    {
        return new self();
    }

    /** @return array{remove_keyboard: true} */
    public static function remove(): array
    {
        return ['remove_keyboard' => true];
    }

    /** @return array<string, mixed> */
    public static function forceReply(?string $placeholder = null): array
    {
        return array_filter(
            ['force_reply' => true, 'input_field_placeholder' => $placeholder],
            static fn (mixed $value): bool => $value !== null,
        );
    }

    public function text(string $label): self
    {
        return $this->button(['text' => $label]);
    }

    public function requestContact(string $label): self
    {
        return $this->button(['text' => $label, 'request_contact' => true]);
    }

    public function requestLocation(string $label): self
    {
        return $this->button(['text' => $label, 'request_location' => true]);
    }

    public function webApp(string $label, string $url): self
    {
        return $this->button(['text' => $label, 'web_app' => ['url' => $url]]);
    }

    /** @param array<string, mixed> $button Any KeyboardButton. */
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

    public function resized(bool $value = true): self
    {
        $this->options['resize_keyboard'] = $value;

        return $this;
    }

    public function oneTime(bool $value = true): self
    {
        $this->options['one_time_keyboard'] = $value;

        return $this;
    }

    public function persistent(bool $value = true): self
    {
        $this->options['is_persistent'] = $value;

        return $this;
    }

    public function placeholder(string $text): self
    {
        $this->options['input_field_placeholder'] = $text;

        return $this;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $rows = $this->rows;
        if ($this->current !== []) {
            $rows[] = $this->current;
        }

        return ['keyboard' => $rows] + $this->options;
    }
}
