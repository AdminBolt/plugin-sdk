<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Support;

use AdminBolt\Plugin\Manifest;

/**
 * A plugin's own translations: lang/<locale>.json next to plugin.json.
 *
 * Each file maps the English text to the translation, the way the panel's
 * own JSON language files do, so a string with no translation is simply
 * shown in English. Placeholders are Laravel's, a colon and a name:
 *
 *     {"Analytics is on for :domain.": "Анализите са включени за :domain."}
 *
 * The panel reads the same files for what it draws from the manifest (page
 * titles in the menu, settings labels), so a plugin translated once is
 * translated everywhere.
 */
final class Translator
{
    /** @var array<string, array<string, string>> */
    private array $loaded = [];

    public function __construct(private readonly ?string $directory)
    {
    }

    public static function forManifest(Manifest $manifest): self
    {
        $root = $manifest->directory();

        return new self($root === null ? null : $root . '/lang');
    }

    /**
     * The text in the locale, or the text itself when there is no
     * translation, with each :placeholder filled in either way.
     *
     * @param array<string, scalar|null> $replace
     */
    public function translate(string $text, array $replace = [], string $locale = 'en'): string
    {
        $line = $this->lines($locale)[$text] ?? '';

        return self::replace($line !== '' ? $line : $text, $replace);
    }

    /**
     * The translations for a locale. The exact file first (pt_BR), then the
     * language alone (pt), so a plugin translated into German is German for
     * de_AT too.
     *
     * @return array<string, string>
     */
    public function lines(string $locale): array
    {
        $locale = str_replace('-', '_', $locale);

        if (!preg_match('/^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,4})?$/', $locale)) {
            return [];
        }

        if (array_key_exists($locale, $this->loaded)) {
            return $this->loaded[$locale];
        }

        $lines = $this->read($locale);

        if ($lines === [] && str_contains($locale, '_')) {
            $lines = $this->read(strtok($locale, '_') ?: $locale);
        }

        return $this->loaded[$locale] = $lines;
    }

    /**
     * The locales the plugin ships a file for.
     *
     * @return list<string>
     */
    public function locales(): array
    {
        if ($this->directory === null || !is_dir($this->directory)) {
            return [];
        }

        $locales = [];

        foreach ((array) glob($this->directory . '/*.json') as $file) {
            $locales[] = basename((string) $file, '.json');
        }

        sort($locales);

        return $locales;
    }

    /**
     * Fill in :placeholders, longest name first so :domain_name is not
     * mistaken for :domain.
     *
     * @param array<string, scalar|null> $replace
     */
    public static function replace(string $line, array $replace): string
    {
        if ($replace === []) {
            return $line;
        }

        uksort($replace, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($replace as $key => $value) {
            $line = str_replace(':' . $key, (string) $value, $line);
        }

        return $line;
    }

    /** @return array<string, string> */
    private function read(string $locale): array
    {
        if ($this->directory === null) {
            return [];
        }

        $file = $this->directory . '/' . $locale . '.json';

        if (!is_file($file)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($file), true);

        if (!is_array($data)) {
            return [];
        }

        $lines = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $lines[$key] = $value;
            }
        }

        return $lines;
    }
}
