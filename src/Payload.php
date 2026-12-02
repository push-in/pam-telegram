<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * Encodes Bot API parameters: JSON when there is nothing to upload, otherwise
 * multipart/form-data. Nested InputFile values (sendMediaGroup, editMessageMedia…)
 * become `attach://` references automatically.
 *
 * @internal
 */
final class Payload
{
    /**
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public static function encode(array $params): array
    {
        /** @var array<string, InputFile> $files */
        $files = [];
        $fields = [];
        foreach ($params as $name => $value) {
            if ($value === null) {
                continue;
            }
            if ($value instanceof InputFile) {
                $files[$name] = $value;
                continue;
            }
            $fields[$name] = self::normalize($value, $files);
        }

        if ($files === []) {
            return [
                json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ['content-type' => 'application/json'],
            ];
        }

        $boundary = '----pam-telegram-' . bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--{$boundary}\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($name) . "\"\r\n\r\n"
                . self::scalar($value) . "\r\n";
        }
        foreach ($files as $name => $file) {
            $body .= "--{$boundary}\r\n"
                . 'Content-Disposition: form-data; name="' . self::quote($name)
                . '"; filename="' . self::quote($file->filename) . "\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n"
                . $file->contents() . "\r\n";
        }
        $body .= "--{$boundary}--\r\n";

        return [$body, ['content-type' => 'multipart/form-data; boundary=' . $boundary]];
    }

    /** @param array<string, InputFile> $files */
    private static function normalize(mixed $value, array &$files): mixed
    {
        if ($value instanceof InputFile) {
            $name = 'file' . count($files);
            $files[$name] = $value;

            return 'attach://' . $name;
        }
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        }
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $key => $item) {
            if ($item !== null) {
                $result[$key] = self::normalize($item, $files);
            }
        }

        return $result;
    }

    private static function scalar(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }

    private static function quote(string $value): string
    {
        return str_replace(['"', "\r", "\n", '\\'], '', $value);
    }
}
