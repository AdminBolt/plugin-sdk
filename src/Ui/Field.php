<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Ui;

/**
 * One input in a {@see Form}.
 */
final class Field implements \JsonSerializable
{
    public const TYPE_TEXT = 'text';
    public const TYPE_TEXTAREA = 'textarea';
    public const TYPE_NUMBER = 'number';
    public const TYPE_SELECT = 'select';
    public const TYPE_TOGGLE = 'toggle';
    public const TYPE_SECRET = 'secret';
    public const TYPE_DATE = 'date';
    public const TYPE_EMAIL = 'email';
    public const TYPE_URL = 'url';
    public const TYPE_CHECKBOX_LIST = 'checkbox_list';
    public const TYPE_MULTISELECT = 'multiselect';
    public const TYPE_RADIO = 'radio';
    public const TYPE_CODE = 'code';
    public const TYPE_COLOR = 'color';
    public const TYPE_KEY_VALUE = 'key_value';
    public const TYPE_REPEATER = 'repeater';
    public const TYPE_FILE = 'file';

    /** What a repeater's rows may hold: one value per input, nothing nested. */
    private const ROW_TYPES = [
        self::TYPE_TEXT, self::TYPE_TEXTAREA, self::TYPE_NUMBER, self::TYPE_SELECT,
        self::TYPE_TOGGLE, self::TYPE_DATE, self::TYPE_EMAIL, self::TYPE_URL, self::TYPE_COLOR,
    ];

    private mixed $value = null;

    private bool $required = false;

    private ?string $help = null;

    private ?string $placeholder = null;

    /** @var array<string, string> */
    private array $options = [];

    private bool $disabled = false;

    private ?int $rows = null;

    private ?string $language = null;

    /** @var list<Field> a repeater's inputs, one set per row */
    private array $schema = [];

    /** @var array{key: string, value: string}|null a key-value field's column headings */
    private ?array $columns = null;

    private ?string $accept = null;

    private ?int $maxKilobytes = null;

    private function __construct(
        private readonly string $name,
        private readonly string $label,
        private readonly string $type,
    ) {
    }

    public static function text(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_TEXT);
    }

    public static function textarea(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_TEXTAREA);
    }

    public static function number(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_NUMBER);
    }

    /** @param array<string, string> $options value to label */
    public static function select(string $name, string $label, array $options): self
    {
        $field = new self($name, $label, self::TYPE_SELECT);
        $field->options = $options;

        return $field;
    }

    public static function toggle(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_TOGGLE);
    }

    /**
     * A write-only input. The panel renders it masked and, when the plugin
     * sends a value back, sends the placeholder rather than the secret, so a
     * stored credential is never re-served to the browser.
     */
    public static function secret(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_SECRET);
    }

    public static function date(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_DATE);
    }

    public static function email(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_EMAIL);
    }

    public static function url(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_URL);
    }

    /**
     * Several of the options at once, as checkboxes. The value is the list of
     * the checked option keys.
     *
     * @param array<string, string> $options value to label
     */
    public static function checkboxList(string $name, string $label, array $options): self
    {
        $field = new self($name, $label, self::TYPE_CHECKBOX_LIST);
        $field->options = $options;

        return $field;
    }

    /**
     * Several of the options at once, as one dropdown. The value is the list
     * of the chosen option keys.
     *
     * @param array<string, string> $options value to label
     */
    public static function multiselect(string $name, string $label, array $options): self
    {
        $field = new self($name, $label, self::TYPE_MULTISELECT);
        $field->options = $options;

        return $field;
    }

    /**
     * One of a few options, all of them on show.
     *
     * @param array<string, string> $options value to label
     */
    public static function radio(string $name, string $label, array $options): self
    {
        $field = new self($name, $label, self::TYPE_RADIO);
        $field->options = $options;

        return $field;
    }

    /**
     * A block of configuration or code, in a fixed-width font, with tabs and
     * line breaks kept. The language is a hint for the panel, such as "json",
     * "yaml", "nginx" or "php".
     */
    public static function code(string $name, string $label, string $language = 'text'): self
    {
        $field = new self($name, $label, self::TYPE_CODE);
        $field->language = $language;

        return $field;
    }

    /** A colour, as "#rrggbb". */
    public static function color(string $name, string $label): self
    {
        return new self($name, $label, self::TYPE_COLOR);
    }

    /**
     * Pairs the viewer adds and removes: headers, environment variables,
     * labels. The value is an object of key to value; rows with an empty key
     * are dropped.
     */
    public static function keyValue(string $name, string $label, string $keyLabel = 'Key', string $valueLabel = 'Value'): self
    {
        $field = new self($name, $label, self::TYPE_KEY_VALUE);
        $field->columns = ['key' => $keyLabel, 'value' => $valueLabel];

        return $field;
    }

    /**
     * Rows of the same few inputs, added and removed by the viewer: a list of
     * hosts with a port each, a list of rules. The value is a list of
     * objects, one per row, keyed by the inputs' names.
     *
     * A row holds plain inputs only; no repeater in a repeater, no files.
     */
    public static function repeater(string $name, string $label, Field ...$fields): self
    {
        foreach ($fields as $field) {
            if (!in_array($field->type, self::ROW_TYPES, true)) {
                throw new \InvalidArgumentException(sprintf('A repeater row cannot hold a "%s" input (%s).', $field->type, $field->name));
            }
        }

        $repeater = new self($name, $label, self::TYPE_REPEATER);
        $repeater->schema = array_values($fields);

        return $repeater;
    }

    /**
     * A file the viewer uploads. It reaches the action as the file itself,
     * read with $request->file($name); see {@see UploadedFile}.
     *
     * @param string|null $accept what the file picker offers, as in HTML:
     *        ".csv,.txt" or "image/*"
     * @param int|null $maxKilobytes the most the panel takes; the panel's own
     *        limit applies when it is lower
     */
    public static function file(string $name, string $label, ?string $accept = null, ?int $maxKilobytes = null): self
    {
        $field = new self($name, $label, self::TYPE_FILE);
        $field->accept = $accept;
        $field->maxKilobytes = $maxKilobytes;

        return $field;
    }

    /** How many lines a textarea or a code field shows before it scrolls. */
    public function rows(int $rows): self
    {
        $this->rows = max(1, $rows);

        return $this;
    }

    public function value(mixed $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function help(string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function disabled(bool $disabled = true): self
    {
        $this->disabled = $disabled;

        return $this;
    }

    public function name(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return array_filter([
            'name' => $this->name,
            'label' => $this->label,
            'type' => $this->type,
            // A secret's value is never sent to the browser, whatever the
            // plugin passed. Showing the operator that one is set is the job
            // of the placeholder.
            'value' => $this->type === self::TYPE_SECRET ? null : $this->value,
            'required' => $this->required ?: null,
            'help' => $this->help,
            'placeholder' => $this->placeholder,
            'options' => $this->options ?: null,
            'disabled' => $this->disabled ?: null,
            'rows' => $this->rows,
            'language' => $this->language,
            'fields' => $this->schema ?: null,
            'columns' => $this->columns,
            'accept' => $this->accept,
            'max_kb' => $this->maxKilobytes,
        ], static fn ($value) => $value !== null);
    }
}
