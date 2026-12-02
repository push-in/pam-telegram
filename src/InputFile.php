<?php

declare(strict_types=1);

namespace Pam\Telegram;

/**
 * A file to upload. Pass a plain string (file_id or URL) to reuse files that
 * Telegram already has; use this class only for new uploads.
 */
final class InputFile
{
    private function __construct(
        private readonly ?string $path,
        private readonly ?string $contents,
        public readonly string $filename,
    ) {
    }

    public static function fromPath(string $path, ?string $filename = null): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException('File is not readable: ' . basename($path));
        }

        return new self($path, null, $filename ?? basename($path));
    }

    public static function fromContents(string $contents, string $filename): self
    {
        return new self(null, $contents, $filename);
    }

    /** Read lazily, only when the request is sent. */
    public function contents(): string
    {
        if ($this->contents !== null) {
            return $this->contents;
        }
        $contents = @file_get_contents((string) $this->path);
        if ($contents === false) {
            throw new \RuntimeException('File could not be read: ' . $this->filename);
        }

        return $contents;
    }
}
