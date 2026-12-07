<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Tests\TestCase;
use AdminBolt\Plugin\Ui\Action;
use AdminBolt\Plugin\Ui\Chart;
use AdminBolt\Plugin\Ui\Field;
use AdminBolt\Plugin\Ui\Form;
use AdminBolt\Plugin\Ui\Tabs;
use AdminBolt\Plugin\Ui\Text;
use AdminBolt\Plugin\Ui\UiRequest;
use AdminBolt\Plugin\Ui\UploadedFile;

/**
 * The inputs, modal forms, steps, tabs and charts a page can describe, as
 * the panel receives them.
 */
final class UiInputsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function json(\JsonSerializable $component): array
    {
        return json_decode((string) json_encode($component), true);
    }

    public function test_the_list_inputs_carry_their_options(): void
    {
        self::assertSame(
            ['name' => 'features', 'label' => 'Features', 'type' => 'checkbox_list', 'options' => ['waf' => 'Firewall']],
            $this->json(Field::checkboxList('features', 'Features', ['waf' => 'Firewall'])),
        );
        self::assertSame('multiselect', $this->json(Field::multiselect('r', 'R', ['eu' => 'Europe']))['type']);
        self::assertSame('radio', $this->json(Field::radio('p', 'P', ['a' => 'A']))['type']);
    }

    public function test_a_code_field_names_its_language_and_its_height(): void
    {
        $field = $this->json(Field::code('config', 'Configuration', 'json')->rows(12));

        self::assertSame(['code', 'json', 12], [$field['type'], $field['language'], $field['rows']]);
    }

    public function test_a_key_value_field_names_its_columns(): void
    {
        self::assertSame(
            ['key' => 'Header', 'value' => 'Value'],
            $this->json(Field::keyValue('headers', 'Headers', 'Header'))['columns'],
        );
    }

    public function test_a_repeater_carries_its_row_inputs(): void
    {
        $field = $this->json(Field::repeater('hosts', 'Hosts', Field::text('host', 'Host'), Field::number('port', 'Port')));

        self::assertSame(['host', 'port'], array_column($field['fields'], 'name'));
    }

    public function test_a_repeater_row_cannot_hold_a_file_or_another_repeater(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Field::repeater('rows', 'Rows', Field::file('upload', 'Upload'));
    }

    public function test_a_file_input_names_what_it_accepts_and_its_limit(): void
    {
        $field = $this->json(Field::file('import', 'Import', '.csv', 512));

        self::assertSame(['file', '.csv', 512], [$field['type'], $field['accept'], $field['max_kb']]);
    }

    public function test_an_action_can_ask_for_values_in_a_modal(): void
    {
        $action = $this->json(
            Action::make('rename', 'Rename')
                ->form(Field::text('new_name', 'New name')->required())
                ->modal('Rename the site', null, 'Rename it'),
        );

        self::assertSame('new_name', $action['form'][0]['name']);
        self::assertTrue($action['form'][0]['required']);
        self::assertSame(['heading' => 'Rename the site', 'submit_label' => 'Rename it'], $action['modal']);
    }

    public function test_an_action_without_a_form_is_drawn_as_before(): void
    {
        $action = $this->json(Action::make('sync', 'Sync'));

        self::assertArrayNotHasKey('form', $action);
        self::assertArrayNotHasKey('modal', $action);
    }

    public function test_a_form_in_steps_sends_its_steps_and_no_loose_fields(): void
    {
        $form = $this->json(
            Form::make('setup')
                ->step('Account', Field::text('account', 'Account'))
                ->step('Region', Field::select('region', 'Region', ['eu' => 'Europe'])),
        );

        self::assertSame([], $form['fields']);
        self::assertSame(['Account', 'Region'], array_column($form['steps'], 'label'));
        self::assertSame('account', $form['steps'][0]['fields'][0]['name']);
    }

    public function test_fields_next_to_steps_become_a_last_step(): void
    {
        $form = $this->json(Form::make('setup')->step('Account', Field::text('a', 'A'))->fields(Field::text('b', 'B')));

        self::assertCount(2, $form['steps']);
        self::assertSame('b', $form['steps'][1]['fields'][0]['name']);
    }

    public function test_tabs_carry_each_tabs_components(): void
    {
        $tabs = $this->json(Tabs::make()->tab('Overview', Text::make('Hello'))->icon('heroicon-o-home')->tab('Logs'));

        self::assertSame('tabs', $tabs['type']);
        self::assertSame(['Overview', 'Logs'], array_column($tabs['tabs'], 'label'));
        self::assertSame('heroicon-o-home', $tabs['tabs'][0]['icon']);
        self::assertArrayNotHasKey('icon', $tabs['tabs'][1]);
    }

    public function test_a_chart_sends_numbers_not_styling(): void
    {
        $chart = $this->json(Chart::bar('Hits')->labels(['Mon', 'Tue'])->dataset('Hits', [1, '2.5'])->height(5000));

        self::assertSame(['chart', 'bar', 'Hits'], [$chart['type'], $chart['chart'], $chart['heading']]);
        self::assertSame(['Mon', 'Tue'], $chart['labels']);
        self::assertSame([['label' => 'Hits', 'data' => [1, 2.5]]], $chart['datasets']);
        self::assertSame(800, $chart['height']);
    }

    public function test_an_uploaded_file_is_read_from_the_input(): void
    {
        $request = UiRequest::fromArray([
            'slug' => 'import',
            'panel' => 'client',
            'action' => 'save',
            'input' => ['import' => ['name' => '../../etc/hosts.csv', 'type' => 'text/csv', 'size' => 4, 'content' => base64_encode('a,b'."\n")]],
        ]);

        $file = $request->file('import');

        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertSame('hosts.csv', $file->name);
        self::assertSame("a,b\n", $file->contents());
        self::assertSame(4, $file->size);
        self::assertNull($request->file('missing'));
    }
}
