<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Webhook;

/**
 * What the panel answers the caller of a webhook. A status, a body and its
 * content type: the panel sends no other header a plugin chooses.
 */
final class WebhookResponse implements \JsonSerializable
{
    private function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly string $contentType,
    ) {
    }

    /** 200 with an empty body: what most providers want to hear. */
    public static function ok(): self
    {
        return new self(200, '', 'text/plain');
    }

    /** @param array<mixed> $data */
    public static function json(array $data, int $status = 200): self
    {
        return new self(self::status($status), (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json');
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self(self::status($status), $body, 'text/plain');
    }

    /** The call is not one the plugin accepts: a bad signature, an unknown event. */
    public static function refuse(int $status = 403, string $message = ''): self
    {
        return new self(self::status($status), $message, 'text/plain');
    }

    /** @return array{status: int, body: string, content_type: string} */
    public function jsonSerialize(): array
    {
        return ['status' => $this->status, 'body' => $this->body, 'content_type' => $this->contentType];
    }

    private static function status(int $status): int
    {
        return $status >= 200 && $status <= 599 ? $status : 500;
    }
}
