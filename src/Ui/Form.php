<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Ui;

/**
 * Inputs and a submit button.
 *
 * Submitting sends the values to the action named by submit(), which the
 * plugin must have registered. Validate them on arrival: "required" is a
 * courtesy to the person filling the form in, not a guarantee to the plugin.
 */
final class Form implements Component
{
    /** @var list<Field> */
    private array $fields = [];

    private string $submitLabel = 'Save';

    private ?string $description = null;

    /** @var list<array{label: string, description?: string, fields: list<Field>}> */
    private array $steps = [];

    private function __construct(private readonly string $action)
    {
    }

    /**
     * @param string $action the registered action name that receives the
     *        submitted values
     */
    public static function make(string $action): self
    {
        return new self($action);
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = [...$this->fields, ...$fields];

        return $this;
    }

    /**
     * One step of a form that is filled in a step at a time, with Back and
     * Next between them and the submit button on the last. All the steps are
     * submitted together, to the one action, as one set of values: a step is
     * how the form is shown, not a separate request.
     *
     * A form has steps or fields, not both; fields() added to a form with
     * steps are shown on a last step of their own.
     */
    public function step(string $label, Field ...$fields): self
    {
        $this->steps[] = ['label' => $label, 'fields' => array_values($fields)];

        return $this;
    }

    public function submitLabel(string $label): self
    {
        $this->submitLabel = $label;

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function action(): string
    {
        return $this->action;
    }

    public function type(): string
    {
        return 'form';
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return array_filter([
            'type' => $this->type(),
            'action' => $this->action,
            'fields' => $this->steps === [] ? $this->fields : [],
            'steps' => $this->steps === [] ? null : $this->allSteps(),
            'submit_label' => $this->submitLabel,
            'description' => $this->description,
        ], static fn ($value) => $value !== null);
    }

    /** @return list<array{label: string, fields: list<Field>}> */
    private function allSteps(): array
    {
        $steps = $this->steps;

        if ($this->fields !== []) {
            $steps[] = ['label' => '', 'fields' => $this->fields];
        }

        return $steps;
    }
}
