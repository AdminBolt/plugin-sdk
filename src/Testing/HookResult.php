<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Testing;

/**
 * What the plugin answered a hook delivery or a job, as the panel reads it.
 */
final class HookResult
{
    /**
     * @param array<string, mixed> $mutations
     * @param array<string, mixed> $data
     * @param array<string, mixed> $raw
     */
    private function __construct(
        public readonly int $httpStatus,
        public readonly string $status,
        public readonly ?string $message,
        public readonly array $mutations,
        public readonly array $data,
        public readonly array $raw,
    ) {
    }

    /** @param array{status: int, body: array<string, mixed>} $result */
    public static function from(array $result): self
    {
        $body = $result['body'];

        return new self(
            httpStatus: $result['status'],
            status: (string) ($body['status'] ?? 'error'),
            message: is_string($body['message'] ?? null) ? $body['message'] : null,
            mutations: is_array($body['mutations'] ?? null) ? $body['mutations'] : [],
            data: is_array($body['data'] ?? null) ? $body['data'] : [],
            raw: $body,
        );
    }

    public function ok(): bool
    {
        return $this->status === 'ok';
    }

    public function rejected(): bool
    {
        return $this->status === 'reject';
    }

    /** An error: the panel retries a notification or a job that answers this. */
    public function failed(): bool
    {
        return $this->status === 'error';
    }
}
