<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Ui;

/**
 * Parts of a page side by side, one on show at a time: Overview, Settings,
 * Logs. Every tab's components are sent with the page, so switching tabs
 * asks the plugin for nothing; a tab whose content is expensive belongs on
 * a page of its own.
 */
final class Tabs implements Component
{
    /** @var list<array{label: string, icon: ?string, components: list<Component>}> */
    private array $tabs = [];

    private function __construct()
    {
    }

    public static function make(): self
    {
        return new self();
    }

    public function tab(string $label, Component ...$components): self
    {
        $this->tabs[] = ['label' => $label, 'icon' => null, 'components' => array_values($components)];

        return $this;
    }

    /** An icon on the tab added last. */
    public function icon(string $heroicon): self
    {
        if ($this->tabs !== []) {
            $this->tabs[array_key_last($this->tabs)]['icon'] = $heroicon;
        }

        return $this;
    }

    public function type(): string
    {
        return 'tabs';
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type(),
            'tabs' => array_map(
                static fn (array $tab): array => array_filter($tab, static fn ($value) => $value !== null),
                $this->tabs,
            ),
        ];
    }
}
