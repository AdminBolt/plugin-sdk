<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Testing;

/**
 * What the caller of a webhook would get back through the panel.
 */
final class WebhookResult
{
    private function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly string $contentType,
    ) {
    }

    /** @param array{status: int, body: array<string, mixed>} $result */
    public static function from(array $result): self
    {
        $response = $result['body']['response'] ?? null;

        // The panel answers 404 for a webhook the plugin does not have, and
        // 502 for an answer it cannot use.
        if ($result['status'] === 404) {
            return new self(404, '', 'text/plain');
        }

        if (($result['body']['status'] ?? null) !== 'ok' || !is_array($response)) {
            return new self(502, '', 'text/plain');
        }

        return new self(
            (int) ($response['status'] ?? 200),
            (string) ($response['body'] ?? ''),
            (string) ($response['content_type'] ?? 'text/plain'),
        );
    }

    /** @return array<mixed> */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }
}
