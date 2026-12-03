<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Ui;

/**
 * Numbers over time or across a few categories, drawn by the panel.
 *
 *     Chart::line('Requests a day')
 *         ->labels(['Mon', 'Tue', 'Wed'])
 *         ->dataset('Hits', [120, 340, 210])
 *         ->dataset('Blocked', [4, 12, 7]);
 *
 * Every dataset has one number per label. The panel picks the colours, so
 * the chart follows the operator's theme and the dark mode; a plugin sends
 * numbers, not styling.
 */
final class Chart implements Component
{
    public const LINE = 'line';
    public const BAR = 'bar';
    public const PIE = 'pie';
    public const DOUGHNUT = 'doughnut';

    /** @var list<string> */
    private array $labels = [];

    /** @var list<array{label: string, data: list<int|float>}> */
    private array $datasets = [];

    private ?string $description = null;

    private ?int $height = null;

    private function __construct(
        private readonly string $chart,
        private readonly ?string $heading,
    ) {
    }

    public static function line(?string $heading = null): self
    {
        return new self(self::LINE, $heading);
    }

    public static function bar(?string $heading = null): self
    {
        return new self(self::BAR, $heading);
    }

    /** Shares of one whole. One dataset; the labels name the slices. */
    public static function pie(?string $heading = null): self
    {
        return new self(self::PIE, $heading);
    }

    public static function doughnut(?string $heading = null): self
    {
        return new self(self::DOUGHNUT, $heading);
    }

    /** @param list<string> $labels what each number is for: days, hosts, slices */
    public function labels(array $labels): self
    {
        $this->labels = array_values(array_map('strval', $labels));

        return $this;
    }

    /** @param list<int|float> $data one number per label */
    public function dataset(string $label, array $data): self
    {
        $this->datasets[] = [
            'label' => $label,
            'data' => array_values(array_map(
                static fn (mixed $value): int|float => is_int($value) || is_float($value) ? $value : (float) $value,
                $data,
            )),
        ];

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** The most the chart is allowed to be, in pixels. */
    public function height(int $pixels): self
    {
        $this->height = max(120, min(800, $pixels));

        return $this;
    }

    public function type(): string
    {
        return 'chart';
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return array_filter([
            'type' => $this->type(),
            'chart' => $this->chart,
            'heading' => $this->heading,
            'description' => $this->description,
            'labels' => $this->labels,
            'datasets' => $this->datasets,
            'height' => $this->height,
        ], static fn ($value) => $value !== null);
    }
}
