<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Ui;

/**
 * A file the viewer uploaded through a {@see Field::file()} input.
 *
 * The panel takes the upload, holds it to its own size limit and hands it
 * over inside the signed request, so the plugin never runs an upload
 * endpoint of its own. The name and the type are what the viewer's browser
 * said: check the contents, not the name, before trusting what it is.
 */
final class UploadedFile
{
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly int $size,
        private readonly string $contents,
    ) {
    }

    /** The file as the panel sent it, or null when the input held no file. */
    public static function fromInput(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['content'] ?? null)) {
            return null;
        }

        $contents = base64_decode($value['content'], true);

        if ($contents === false) {
            return null;
        }

        return new self(
            name: basename(str_replace('\\', '/', (string) ($value['name'] ?? 'upload'))),
            type: (string) ($value['type'] ?? 'application/octet-stream'),
            size: strlen($contents),
            contents: $contents,
        );
    }

    public function contents(): string
    {
        return $this->contents;
    }

    /** Writes the file out, for a plugin that wants it on disk. */
    public function moveTo(string $path): void
    {
        if (file_put_contents($path, $this->contents) === false) {
            throw new \RuntimeException(sprintf('Could not write the upload to %s.', $path));
        }
    }
}
