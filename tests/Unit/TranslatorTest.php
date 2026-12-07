<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Support\Translator;
use AdminBolt\Plugin\Tests\TestCase;
use AdminBolt\Plugin\Ui\UiRequest;

final class TranslatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/sdk-lang-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0o755, true);
        file_put_contents($this->directory . '/bg.json', json_encode([
            'Turn on' => 'Включи',
            'Analytics is on for :domain.' => 'Анализите са включени за :domain.',
            'Left blank' => '',
        ], JSON_UNESCAPED_UNICODE));
        file_put_contents($this->directory . '/pt.json', json_encode(['Turn on' => 'Ligar']));
        file_put_contents($this->directory . '/de.json', 'not json');
    }

    protected function tearDown(): void
    {
        array_map('unlink', (array) glob($this->directory . '/*'));
        rmdir($this->directory);

        parent::tearDown();
    }

    public function test_it_translates_and_fills_in_placeholders(): void
    {
        $t = new Translator($this->directory);

        self::assertSame('Включи', $t->translate('Turn on', [], 'bg'));
        self::assertSame('Анализите са включени за acme.test.', $t->translate('Analytics is on for :domain.', ['domain' => 'acme.test'], 'bg'));
    }

    public function test_anything_missing_is_english(): void
    {
        $t = new Translator($this->directory);

        self::assertSame('Turn off', $t->translate('Turn off', [], 'bg'));
        self::assertSame('Left blank', $t->translate('Left blank', [], 'bg'));
        self::assertSame('Turn on', $t->translate('Turn on', [], 'fr'));
        // A file that is not JSON is no translation, not an error.
        self::assertSame('Turn on', $t->translate('Turn on', [], 'de'));
        self::assertSame('Turn on', (new Translator(null))->translate('Turn on', [], 'bg'));
    }

    public function test_a_regional_locale_falls_back_to_its_language(): void
    {
        $t = new Translator($this->directory);

        self::assertSame('Ligar', $t->translate('Turn on', [], 'pt_BR'));
        self::assertSame('Ligar', $t->translate('Turn on', [], 'pt-PT'));
    }

    public function test_a_locale_cannot_name_a_file_outside_lang(): void
    {
        self::assertSame([], (new Translator($this->directory))->lines('../bg'));
    }

    public function test_the_longest_placeholder_is_filled_first(): void
    {
        self::assertSame('a.test / b', Translator::replace(':domain_name / :domain', ['domain' => 'b', 'domain_name' => 'a.test']));
    }

    public function test_it_lists_the_languages_shipped(): void
    {
        self::assertSame(['bg', 'de', 'pt'], (new Translator($this->directory))->locales());
    }

    public function test_a_request_translates_in_the_viewers_language(): void
    {
        $request = UiRequest::fromArray(['slug' => 'report', 'panel' => 'client', 'locale' => 'bg']);

        // Without the plugin's files, English with the placeholders filled.
        self::assertSame('Analytics is on for x.test.', $request->t('Analytics is on for :domain.', ['domain' => 'x.test']));

        $translated = $request->withTranslator(new Translator($this->directory));
        self::assertSame('Анализите са включени за x.test.', $translated->t('Analytics is on for :domain.', ['domain' => 'x.test']));
    }
}
