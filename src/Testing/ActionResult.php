<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Testing;

/**
 * What the plugin answered a button or a form, as the panel reads it.
 */
final class ActionResult
{
    /**
     * @param array<string, mixed> $result
     */
    private function __construct(
        public readonly int $httpStatus,
        public readonly bool $ok,
        public readonly ?string $error,
        public readonly array $result,
    ) {
    }

    /** @param array{status: int, body: array<string, mixed>} $result */
    public static function from(array $result): self
    {
        $body = $result['body'];

        return new self(
            httpStatus: $result['status'],
            ok: ($body['status'] ?? null) === 'ok' && is_array($body['result'] ?? null),
            error: ($body['status'] ?? null) === 'ok' ? null : (is_string($body['message'] ?? null) ? $body['message'] : 'The plugin answered nothing the panel can use.'),
            result: is_array($body['result'] ?? null) ? $body['result'] : [],
        );
    }

    /** The toast the panel shows, if any. */
    public function message(): ?string
    {
        return is_string($this->result['message'] ?? null) ? $this->result['message'] : null;
    }

    /** success, info, warning or danger */
    public function level(): string
    {
        return is_string($this->result['level'] ?? null) ? $this->result['level'] : 'success';
    }

    /** @return array<string, list<string>> errors by input name, from UiResponse::invalid() */
    public function errors(): array
    {
        $errors = [];

        foreach ((array) ($this->result['errors'] ?? []) as $field => $messages) {
            $errors[(string) $field] = array_values(array_map('strval', (array) $messages));
        }

        return $errors;
    }

    public function redirect(): ?string
    {
        return is_string($this->result['redirect'] ?? null) ? $this->result['redirect'] : null;
    }

    public function refreshes(): bool
    {
        return ($this->result['refresh'] ?? false) === true;
    }

    /** The page the action swapped in with UiResponse::replace(), if it did. */
    public function page(): ?PageResult
    {
        return is_array($this->result['page'] ?? null)
            ? PageResult::from(['status' => $this->httpStatus, 'body' => ['status' => 'ok', 'page' => $this->result['page']]])
            : null;
    }
}
