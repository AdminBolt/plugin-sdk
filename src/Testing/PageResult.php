<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Testing;

/**
 * A page as the plugin described it, with the lookups a test needs.
 */
final class PageResult
{
    /**
     * @param array<string, mixed> $page
     */
    private function __construct(
        public readonly int $httpStatus,
        public readonly bool $ok,
        public readonly ?string $error,
        public readonly array $page,
    ) {
    }

    /** @param array{status: int, body: array<string, mixed>} $result */
    public static function from(array $result): self
    {
        $body = $result['body'];

        return new self(
            httpStatus: $result['status'],
            ok: ($body['status'] ?? null) === 'ok' && is_array($body['page'] ?? null),
            error: is_string($body['message'] ?? null) ? $body['message'] : null,
            page: is_array($body['page'] ?? null) ? $body['page'] : [],
        );
    }

    public function heading(): ?string
    {
        return is_string($this->page['heading'] ?? null) ? $this->page['heading'] : null;
    }

    /** Whether this text appears anywhere on the page: a heading, a cell, a label. */
    public function contains(string $text): bool
    {
        $found = false;
        $page = $this->page;

        array_walk_recursive($page, static function (mixed $value) use ($text, &$found): void {
            if (!$found && is_string($value) && str_contains($value, $text)) {
                $found = true;
            }
        });

        return $found;
    }

    /**
     * Every component of a type, at any depth: 'table', 'form', 'chart'...
     *
     * @return list<array<string, mixed>>
     */
    public function components(string $type): array
    {
        $found = [];

        $walk = static function (mixed $node) use (&$walk, &$found, $type): void {
            if (!is_array($node)) {
                return;
            }

            if (($node['type'] ?? null) === $type && !isset($node['name'])) {
                $found[] = $node;
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };

        $walk($this->page);

        return $found;
    }

    /**
     * The names of every button and form on the page, header actions and
     * row actions included: what the viewer could press.
     *
     * @return list<string>
     */
    public function actions(): array
    {
        $names = [];

        $walk = static function (mixed $node) use (&$walk, &$names): void {
            if (!is_array($node)) {
                return;
            }

            if (($node['type'] ?? null) === 'form' && is_string($node['action'] ?? null)) {
                $names[] = $node['action'];
            }

            if (is_string($node['name'] ?? null) && is_string($node['label'] ?? null) && isset($node['style'])) {
                $names[] = $node['name'];
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };

        $walk($this->page);

        return array_values(array_unique($names));
    }

    /**
     * The rows of the first table on the page.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(): array
    {
        $table = $this->components('table')[0] ?? null;

        return is_array($table) && is_array($table['rows'] ?? null) ? array_values($table['rows']) : [];
    }
}
