<?php

declare(strict_types=1);

namespace AdminBolt\Plugin;

use AdminBolt\Plugin\Exception\ManifestException;
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Support\Arr;
use AdminBolt\Plugin\Support\Json;
use AdminBolt\Plugin\Ui\SlotPosition;

/**
 * plugin.json, parsed and validated.
 *
 * The manifest is the only thing the panel reads before it trusts a plugin,
 * so validation happens here rather than in the panel: the CLI runs the same
 * code at package time and the author sees the error before shipping.
 */
final class Manifest
{
    /** A job, event or webhook name. */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    public const FILENAME = 'plugin.json';

    /** Wire format version. Bumped only for a breaking manifest change. */
    public const CONTRACT = 1;

    private const ID_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    /**
     * What a declared command's parameter may be. No free string, on purpose:
     * a parameter a plugin can fill with anything is a command a plugin can
     * rewrite, and then the approval screen described something else.
     */
    private const PARAMETER_TYPES = ['enum', 'path', 'token', 'pattern', 'int'];

    /**
     * What a screenshot may be. No SVG: it can carry script, the same reason
     * it is absent from what a theme may ship beside its stylesheet.
     */
    /**
     * The programs the panel itself is configured to run. A plugin's own
     * program may not take one of these names: "php" in a command must mean
     * the panel's php, whatever plugin declared it.
     */
    public const SERVER_PROGRAMS = ['php', 'composer', 'git', 'npm', 'node', 'tail', 'find'];

    /** The most a declared stdin document may be, whatever a manifest asks for. */
    public const STDIN_MAX_BYTES = 1048576;

    public const STDIN_DEFAULT_BYTES = 65536;

    private const SCREENSHOT_TYPES = ['png', 'jpg', 'jpeg', 'webp', 'avif', 'gif'];

    /** Up to six pictures on a card; more than that is a page that scrolls. */
    private const SCREENSHOT_LIMIT = 6;

    /**
     * @param array<mixed> $raw
     */
    private function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $version,
        public readonly array $raw,
        public readonly ?string $path = null,
    ) {
    }

    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw ManifestException::notFound($path);
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw ManifestException::notFound($path);
        }

        return self::fromArray(Json::decode($contents, self::FILENAME), $path);
    }

    /**
     * Finds plugin.json by walking up from a starting directory, so an
     * entrypoint in public/ or bin/ does not have to hardcode "../".
     */
    public static function discover(string $startDirectory): self
    {
        $directory = realpath($startDirectory) ?: $startDirectory;

        for ($depth = 0; $depth < 6; $depth++) {
            $candidate = $directory . '/' . self::FILENAME;

            if (is_file($candidate)) {
                return self::fromFile($candidate);
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                break;
            }

            $directory = $parent;
        }

        throw ManifestException::notFound($startDirectory . '/' . self::FILENAME);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, ?string $path = null): self
    {
        $errors = self::validate($data);

        if ($errors !== []) {
            throw ManifestException::invalid($path ?? self::FILENAME, $errors);
        }

        return new self(
            id: (string) $data['id'],
            name: (string) $data['name'],
            version: (string) $data['version'],
            raw: $data,
            path: $path,
        );
    }

    /**
     * Every problem at once, rather than the first: an author fixing a
     * manifest wants the whole list.
     *
     * @param  array<mixed> $data
     * @return list<string>
     */
    public static function validate(array $data): array
    {
        $errors = [];

        foreach (['id', 'name', 'version'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key]) || trim($data[$key]) === '') {
                $errors[] = sprintf('"%s" is required and must be a non-empty string.', $key);
            }
        }

        if (isset($data['id']) && is_string($data['id']) && preg_match(self::ID_PATTERN, $data['id']) !== 1) {
            $errors[] = '"id" must be lower-case kebab-case, for example "cloudflare-dns". '
                . 'It becomes the plugin directory name, the API key label and the hook route, so it cannot contain spaces, dots or slashes.';
        }

        if (isset($data['version']) && is_string($data['version'])
            && preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.\-]+)?$/', $data['version']) !== 1) {
            $errors[] = '"version" must be a semantic version such as "1.0.0"; the panel compares it to decide whether an update is available.';
        }

        $entrypoint = Arr::get($data, 'runtime.entrypoint');

        if (!is_string($entrypoint) || $entrypoint === '') {
            // Unless there is nothing for the panel to call. A plugin that
            // only carries a theme is a stylesheet: no listener, no secret,
            // and an entrypoint would be a file that never runs.
            if (self::needsListener($data)) {
                $errors[] = '"runtime.entrypoint" is required: the PHP file the panel serves or executes, relative to the plugin root. '
                    . 'A plugin that only ships a theme may leave it out.';
            }
        } elseif (str_contains($entrypoint, '..')) {
            $errors[] = '"runtime.entrypoint" must stay inside the plugin directory.';
        }

        $transport = Arr::get($data, 'runtime.transport', 'http');

        if (!in_array($transport, ['http', 'cli'], true)) {
            $errors[] = '"runtime.transport" must be "http" (the panel POSTs to a listener) or "cli" (the panel executes the entrypoint per delivery).';
        }

        $errors = [...$errors, ...self::validateHooks(Arr::get($data, 'hooks', []))];
        $errors = [...$errors, ...self::validateSettings(Arr::get($data, 'settings', []))];
        $errors = [...$errors, ...self::validateScopes(Arr::get($data, 'api.scopes', []))];
        $errors = [...$errors, ...self::validateUi(Arr::get($data, 'ui', []))];
        $errors = [...$errors, ...self::validateSlots(Arr::get($data, 'slots', []))];
        $errors = [...$errors, ...self::validateTheme(Arr::get($data, 'theme'))];
        $errors = [...$errors, ...self::validateScreenshots(Arr::get($data, 'screenshots', []))];
        $errors = [...$errors, ...self::validateIcon(Arr::get($data, 'icon'))];
        $errors = [...$errors, ...self::validateProvision($data)];
        $errors = [...$errors, ...self::validatePrograms($data)];
        $errors = [...$errors, ...self::validateCommands($data)];
        $errors = [...$errors, ...self::validateNames('jobs', Arr::get($data, 'jobs', []))];
        $errors = [...$errors, ...self::validateNames('events', Arr::get($data, 'events', []))];
        $errors = [...$errors, ...self::validateNames('webhooks', Arr::get($data, 'webhooks', []))];

        return $errors;
    }

    /** @return list<string> */
    private static function validateHooks(mixed $hooks): array
    {
        if ($hooks === []) {
            return [];
        }

        if (!is_array($hooks)) {
            return ['"hooks" must be an array of hook subscriptions.'];
        }

        $errors = [];
        $seen = [];

        foreach ($hooks as $index => $hook) {
            $label = sprintf('hooks[%s]', (string) $index);

            if (is_string($hook)) {
                $hook = ['event' => $hook];
            }

            if (!is_array($hook) || !isset($hook['event']) || !is_string($hook['event'])) {
                $errors[] = $label . ' must be a hook name, or an object with an "event" key.';
                continue;
            }

            $event = $hook['event'];

            if (!Hook::isKnown($event)) {
                $errors[] = $label . ' subscribes to "' . $event . '", which the panel does not dispatch. ' . self::hint($event);
            }

            if (isset($seen[$event])) {
                $errors[] = sprintf('%s subscribes to "%s" twice; one subscription per hook.', $label, $event);
            }

            $seen[$event] = true;

            if (isset($hook['blocking']) && !is_bool($hook['blocking'])) {
                $errors[] = $label . '.blocking must be true or false.';
            }

            if (($hook['blocking'] ?? false) === true && !Hook::isBlockable($event)) {
                $errors[] = sprintf(
                    '%s marks "%s" as blocking, but that hook reports something that already happened. Only these run inside the operation and can veto it: %s.',
                    $label,
                    $event,
                    implode(', ', Hook::blockable())
                );
            }

            $timeout = $hook['timeout'] ?? null;

            if ($timeout !== null && (!is_int($timeout) || $timeout < 1 || $timeout > 30)) {
                $errors[] = $label . '.timeout must be an integer between 1 and 30 seconds. '
                    . 'A blocking hook holds up a user-facing operation, so the panel caps it.';
            }
        }

        return $errors;
    }

    /**
     * The most useful thing to say about a hook name that is not real: the
     * nearest match, rather than all 27 names.
     */
    private static function hint(string $event): string
    {
        $closest = Hook::closest($event);

        if ($closest !== null) {
            return sprintf('Did you mean "%s"?', $closest);
        }

        return sprintf('Known hooks: %s.', implode(', ', Hook::all()));
    }

    /** @return list<string> */
    private static function validateSettings(mixed $settings): array
    {
        if ($settings === []) {
            return [];
        }

        if (!is_array($settings)) {
            return ['"settings" must be an array of setting definitions.'];
        }

        $types = ['string', 'secret', 'bool', 'int', 'select', 'text', 'url'];
        $errors = [];

        foreach ($settings as $index => $setting) {
            $label = sprintf('settings[%s]', (string) $index);

            if (!is_array($setting)) {
                $errors[] = $label . ' must be an object.';
                continue;
            }

            if (!isset($setting['key']) || !is_string($setting['key']) || trim($setting['key']) === '') {
                $errors[] = $label . '.key is required.';
            }

            $type = $setting['type'] ?? 'string';

            if (!in_array($type, $types, true)) {
                $errors[] = sprintf('%s.type must be one of: %s.', $label, implode(', ', $types));
            }

            if ($type === 'select' && !is_array($setting['options'] ?? null)) {
                $errors[] = $label . '.options is required for a select setting.';
            }

            if ($type === 'secret' && array_key_exists('default', $setting)) {
                $errors[] = $label . ' is a secret and must not carry a default value.';
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function validateUi(mixed $ui): array
    {
        if ($ui === []) {
            return [];
        }

        if (!is_array($ui)) {
            return ['"ui" must be an array of page definitions.'];
        }

        $errors = [];
        $seen = [];

        foreach ($ui as $index => $page) {
            $label = sprintf('ui[%s]', (string) $index);

            if (!is_array($page)) {
                $errors[] = $label . ' must be an object.';
                continue;
            }

            $panel = $page['panel'] ?? null;

            if (!in_array($panel, ['admin', 'client', 'reseller'], true)) {
                $errors[] = $label . '.panel must be "admin", "client" or "reseller"; it decides who can open the page.';
            }

            $slug = $page['slug'] ?? null;

            if (!is_string($slug) || preg_match('/^[a-z][a-z0-9-]*$/', $slug) !== 1) {
                $errors[] = $label . '.slug is required and must be lower-case kebab-case; it becomes part of the panel URL.';
            } else {
                // Same slug on two panels is fine and useful, an admin view
                // and a client view of the same thing. Twice on one panel is
                // a collision.
                $key = $panel . '/' . $slug;

                if (isset($seen[$key])) {
                    $errors[] = sprintf('%s declares slug "%s" on the %s panel twice.', $label, $slug, (string) $panel);
                }

                $seen[$key] = true;
            }

            if (!isset($page['title']) || !is_string($page['title']) || trim($page['title']) === '') {
                $errors[] = $label . '.title is required; it is the navigation entry.';
            }

            $render = $page['render'] ?? 'declarative';

            if (!in_array($render, ['declarative', 'iframe'], true)) {
                $errors[] = $label . '.render must be "declarative" (the plugin describes the page and the panel draws it) '
                    . 'or "iframe" (the plugin serves its own HTML, which the panel proxies).';
            }

            $height = $page['height'] ?? 'fill';

            if (!in_array($height, ['fill', 'auto'], true)) {
                $errors[] = $label . '.height must be "fill" (the frame takes the height the panel gives it and scrolls inside) '
                    . 'or "auto" (the frame reports its own height and the page scrolls instead).';
            }

            if (isset($page['edge_to_edge']) && !is_bool($page['edge_to_edge'])) {
                $errors[] = $label . '.edge_to_edge must be true or false.';
            }

            $width = $page['width'] ?? 'default';

            if (!in_array($width, ['default', 'full'], true)) {
                $errors[] = $label . '.width must be "default" (the width the panel centres its own pages at) '
                    . 'or "full" (everything between the navigation and the edge of the window).';
            }

            if ($render !== 'iframe' && (isset($page['height']) || isset($page['edge_to_edge']) || isset($page['width']))) {
                // A declarative page is drawn by the panel, which decides how
                // tall its components are. Accepting a size for one would be
                // accepting a setting that does nothing.
                $errors[] = $label . ' sets a frame size, but only a page with "render": "iframe" has a frame.';
            }

            // A page's front end is served at /ui/{slug} on the plugin's
            // listener, and the panel proxies exactly that. There is nothing
            // to configure, and a path that could be configured would be a
            // path a plugin could point somewhere unintended.
            if (isset($page['path'])) {
                $errors[] = $label . '.path is no longer used. The panel proxies /ui/' . (is_string($slug) ? $slug : '{slug}')
                    . ' on the plugin, and $plugin->app(\'' . (is_string($slug) ? $slug : 'slug') . '\', ...) is what serves it.';
            }
        }

        return $errors;
    }

    /**
     * Where the plugin draws inside the panel's own chrome.
     *
     * A position is one of the names in {@see SlotPosition}, which is the
     * whole catalogue: the panel keeps its own map from those names to
     * wherever it currently draws them, so a plugin declaring "footer" keeps
     * drawing in the footer whatever the panel is built on.
     *
     * @return list<string>
     */
    private static function validateSlots(mixed $slots): array
    {
        if ($slots === []) {
            return [];
        }

        if (!is_array($slots)) {
            return ['"slots" must be an array of slot definitions.'];
        }

        $errors = [];
        $seen = [];

        foreach ($slots as $index => $slot) {
            $label = sprintf('slots[%s]', (string) $index);

            if (!is_array($slot)) {
                $errors[] = $label . ' must be an object.';
                continue;
            }

            $panel = $slot['panel'] ?? null;

            if (!in_array($panel, ['admin', 'client', 'reseller'], true)) {
                $errors[] = $label . '.panel must be "admin", "client" or "reseller"; it decides who sees what is drawn.';
            }

            $position = $slot['position'] ?? null;

            if (!is_string($position) || !SlotPosition::isKnown($position)) {
                $message = $label . '.position must be one of the positions in SlotPosition, for example "footer" '
                    . 'or "sidebar.nav.end".';

                $closest = is_string($position) ? SlotPosition::closest($position) : null;

                $errors[] = $closest === null ? $message : $message . ' Did you mean "' . $closest . '"?';
            }

            $slug = $slot['slug'] ?? null;

            if (!is_string($slug) || preg_match('/^[a-z][a-z0-9-]*$/', $slug) !== 1) {
                $errors[] = $label . '.slug is required and must be lower-case kebab-case; it is what the plugin '
                    . 'registers the slot handler under.';
            } elseif (is_string($position)) {
                $key = $panel . '/' . $position . '/' . $slug;

                if (isset($seen[$key])) {
                    $errors[] = sprintf('%s declares "%s" in %s twice.', $label, $slug, $position);
                }

                $seen[$key] = true;
            }

            $cache = $slot['cache'] ?? null;

            if ($cache !== null && (!is_int($cache) || $cache < 0 || $cache > 3600)) {
                $errors[] = $label . '.cache must be a whole number of seconds between 0 and 3600. A slot renders on '
                    . 'pages that have nothing to do with the plugin, so the panel holds on to what it returned.';
            }

            if (isset($slot['sort']) && !is_int($slot['sort'])) {
                $errors[] = $label . '.sort must be an integer.';
            }
        }

        return $errors;
    }

    /**
     * Whether anything in this manifest needs the panel to be able to call
     * the plugin at all.
     *
     * @param array<mixed> $data
     */
    private static function needsListener(array $data): bool
    {
        foreach (['hooks', 'ui', 'slots', 'commands'] as $key) {
            if (($data[$key] ?? []) !== []) {
                return true;
            }
        }

        return (array) Arr::get($data, 'api.scopes', []) !== [];
    }

    /**
     * The stylesheet a plugin offers the panel to wear.
     *
     * A theme is the one thing a plugin ships that reaches a browser as the
     * plugin wrote it, so the path is checked like a path: relative, inside
     * the plugin, and a stylesheet. The panel serves it as text/css and
     * loads it after its own, which is what makes a theme a file of
     * overrides rather than a rebuild of everything.
     *
     * @return list<string>
     */
    private static function validateTheme(mixed $theme): array
    {
        if ($theme === null) {
            return [];
        }

        if (!is_array($theme)) {
            return ['"theme" must be an object describing one stylesheet.'];
        }

        $errors = [];

        if (!is_string($theme['name'] ?? null) || trim((string) $theme['name']) === '') {
            $errors[] = '"theme.name" is required; it is what an operator picks from the plugins list.';
        }

        $css = $theme['css'] ?? null;

        if (!is_string($css) || $css === '') {
            $errors[] = '"theme.css" is required: the stylesheet, relative to the plugin root, for example "dist/theme.css".';
        } elseif (str_contains($css, '..') || str_starts_with($css, '/')) {
            $errors[] = '"theme.css" must stay inside the plugin directory.';
        } elseif (!str_ends_with(strtolower($css), '.css')) {
            $errors[] = '"theme.css" must be a .css file. The panel serves it as a stylesheet and will serve nothing else.';
        }

        $panels = $theme['panels'] ?? null;

        if ($panels !== null) {
            if (!is_array($panels) || $panels === []) {
                $errors[] = '"theme.panels" must name at least one of "admin", "client" and "reseller". Leave it out for all three.';
            } else {
                foreach ($panels as $panel) {
                    if (!in_array($panel, ['admin', 'client', 'reseller'], true)) {
                        $errors[] = '"theme.panels" may only contain "admin", "client" and "reseller".';
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * Pictures of the plugin, shipped with it.
     *
     * A path is checked the way the theme stylesheet is: relative, inside the
     * plugin, and of a type the panel will actually serve. Not SVG, and never
     * a remote URL - the panel serves these itself rather than sending every
     * administrator's browser to fetch an address a manifest chose.
     *
     * @return list<string>
     */
    private static function validateScreenshots(mixed $screenshots): array
    {
        if ($screenshots === [] || $screenshots === null) {
            return [];
        }

        if (!is_array($screenshots) || !array_is_list($screenshots)) {
            return ['"screenshots" must be an array.'];
        }

        if (count($screenshots) > self::SCREENSHOT_LIMIT) {
            return [sprintf(
                '"screenshots" has %d entries; only the first %d are ever shown.',
                count($screenshots),
                self::SCREENSHOT_LIMIT
            )];
        }

        $errors = [];

        foreach ($screenshots as $index => $screenshot) {
            $path = is_string($screenshot) ? $screenshot : (is_array($screenshot) ? ($screenshot['path'] ?? null) : null);

            if (!is_string($path) || $path === '') {
                $errors[] = sprintf('"screenshots[%d]" must be a path, or an object with a "path".', $index);

                continue;
            }

            $error = self::screenshotPathError($path);

            if ($error !== null) {
                $errors[] = sprintf('"screenshots[%d].path" %s', $index, $error);
            }

            if (!is_array($screenshot)) {
                continue;
            }

            $dark = $screenshot['dark'] ?? null;

            if ($dark !== null) {
                $error = is_string($dark) ? self::screenshotPathError($dark) : 'must be a string.';

                if ($error !== null) {
                    $errors[] = sprintf('"screenshots[%d].dark" %s', $index, $error);
                }
            }

            if (isset($screenshot['caption']) && !is_string($screenshot['caption'])) {
                $errors[] = sprintf('"screenshots[%d].caption" must be a string.', $index);
            }
        }

        return $errors;
    }

    /**
     * The plugin's icon: a Heroicon name, or an image shipped inside the
     * plugin, held to the same rules as a screenshot.
     *
     * @return list<string>
     */
    private static function validateIcon(mixed $icon): array
    {
        if ($icon === null) {
            return [];
        }

        if (!is_string($icon) || $icon === '') {
            return ['"icon" must be a Heroicon name or a path to an image inside the plugin.'];
        }

        if (self::isHeroicon($icon)) {
            return [];
        }

        $error = self::screenshotPathError($icon);

        return $error === null ? [] : [sprintf('"icon" %s', $error)];
    }

    /**
     * Scripts the panel runs as root to set the server up for the plugin.
     *
     * The panel shows each one to an administrator and records the approval
     * against its SHA-256, so what is validated here is what can be approved:
     * a shell script inside the plugin, and arguments that are either plain
     * literals or a {setting} the plugin declares.
     *
     * @param  array<mixed> $data
     * @return list<string>
     */
    private static function validateProvision(array $data): array
    {
        $provision = Arr::get($data, 'provision');

        if ($provision === null) {
            return [];
        }

        if (!is_array($provision) || array_is_list($provision)) {
            return ['"provision" must be an object keyed by install, update, uninstall, backup, restore or the name of an action.'];
        }

        $settings = [];

        foreach ((array) Arr::get($data, 'settings', []) as $setting) {
            if (is_array($setting) && is_string($setting['key'] ?? null)) {
                $settings[] = $setting['key'];
            }
        }

        $errors = [];

        foreach ($provision as $action => $step) {
            $label = sprintf('"provision.%s"', $action);

            $lifecycle = in_array($action, ['install', 'update', 'uninstall', 'backup', 'restore'], true);

            // Anything else is an action an administrator runs by hand from
            // the panel, so it is a name the panel can store and a button it
            // can label.
            if (!$lifecycle && (!is_string($action) || preg_match('/^[a-z][a-z0-9-]{1,15}$/', $action) !== 1)) {
                $errors[] = $label . ' is neither install, update, uninstall, backup or restore nor an action name: lower-case letters, digits and hyphens, up to 16 characters.';

                continue;
            }

            if (!is_array($step) || !is_string($step['script'] ?? null)) {
                $errors[] = $label . '.script is required: the path to a shell script inside the plugin.';

                continue;
            }

            if (str_contains($step['script'], '..') || preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*\.sh$#', $step['script']) !== 1) {
                $errors[] = $label . '.script must be a .sh file inside the plugin, for example provision/install.sh.';
            }

            foreach ((array) ($step['args'] ?? []) as $i => $arg) {
                if (!is_string($arg)) {
                    $errors[] = sprintf('%s.args[%d] must be a string.', $label, $i);
                } elseif (preg_match('/^\{([a-z][a-z0-9_]*)\}$/', $arg, $m) === 1) {
                    if (!in_array($m[1], $settings, true)) {
                        $errors[] = sprintf('%s.args[%d] names the setting "%s", which the manifest does not declare.', $label, $i, $m[1]);
                    }
                } elseif (preg_match('/^[A-Za-z0-9._:\/@+=,-]*$/', $arg) !== 1) {
                    $errors[] = sprintf('%s.args[%d] may only be a {setting} or a plain value: letters, digits and . _ : / @ + = , -', $label, $i);
                }
            }

            $stepLabel = $step['label'] ?? null;

            if ($stepLabel !== null && (!is_string($stepLabel) || trim($stepLabel) === '' || mb_strlen($stepLabel) > 80)) {
                $errors[] = $label . '.label must be a string of up to 80 characters.';
            } elseif (!$lifecycle && $stepLabel === null) {
                $errors[] = $label . '.label is required: it is the button an administrator presses.';
            }

            $timeout = $step['timeout'] ?? null;

            if ($timeout !== null && (!is_int($timeout) || $timeout < 10 || $timeout > 3600)) {
                $errors[] = $label . '.timeout must be an integer between 10 and 3600 seconds.';
            }
        }

        return $errors;
    }

    private static function isHeroicon(string $icon): bool
    {
        return preg_match('/^heroicon-[oms]-[a-z0-9-]+$/', $icon) === 1;
    }

    /**
     * The icon image's path inside the plugin, or null when the icon is a
     * Heroicon name or there is none.
     */
    public function iconPath(): ?string
    {
        $icon = $this->raw['icon'] ?? null;

        return is_string($icon) && $icon !== '' && !self::isHeroicon($icon) ? $icon : null;
    }

    /**
     * What is wrong with a screenshot path, or null if it is fine.
     *
     * Shared between the light path and its dark counterpart: the same file
     * is served the same way regardless of which appearance asked for it.
     */
    private static function screenshotPathError(string $path): ?string
    {
        if (str_contains($path, '..') || str_starts_with($path, '/')) {
            return 'must stay inside the plugin directory.';
        }

        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        if (!in_array($extension, self::SCREENSHOT_TYPES, true)) {
            return sprintf(
                'must be one of: %s. Not SVG, which can carry script.',
                implode(', ', self::SCREENSHOT_TYPES)
            );
        }

        return null;
    }

    /**
     * The commands a plugin asks to run in an account.
     *
     * These are the highest-consequence lines in a manifest, and they are the
     * ones an administrator reads on the approval screen, so the rules are
     * strict and the messages say what to write instead.
     *
     * @param  array<mixed> $data
     * @return list<string>
     */
    private static function validateCommands(array $data): array
    {
        $commands = Arr::get($data, 'commands', []);

        if ($commands === []) {
            return [];
        }

        if (!is_array($commands)) {
            return ['"commands" must be an array of command definitions.'];
        }

        $errors = [];
        $seen = [];
        $scopes = (array) Arr::get($data, 'api.scopes', []);

        if (!in_array('client:cli:execute', $scopes, true)) {
            $errors[] = '"commands" are declared but no "client:cli:execute" scope is asked for, so none of them can run. '
                . 'Add it to "api.scopes": it is what the administrator approves.'
                . (in_array('admin:cli:execute', $scopes, true)
                    ? ' "admin:cli:execute" reaches no endpoint: commands always run through the client API, in one account. '
                        . 'To run them in accounts nobody is looking at, ask for "admin:account-grants:write" as well.'
                    : '');
        }

        $ownPrograms = is_array($data['programs'] ?? null) ? array_keys($data['programs']) : [];

        foreach ($commands as $index => $command) {
            $label = sprintf('commands[%s]', (string) $index);

            if (!is_array($command)) {
                $errors[] = $label . ' must be an object.';
                continue;
            }

            $name = $command['name'] ?? null;

            if (!is_string($name) || preg_match(self::ID_PATTERN, $name) !== 1) {
                $errors[] = $label . '.name is required and must be lower-case kebab-case; it is what the plugin passes to cli()->run().';
                continue;
            }

            if (isset($seen[$name])) {
                $errors[] = sprintf('%s declares "%s" twice; one definition per name.', $label, $name);
            }

            $seen[$name] = true;

            $steps = $command['steps'] ?? null;

            if ($steps === null) {
                if (!isset($command['program'])) {
                    $errors[] = $label . ' needs either a "program" and "args", or a "steps" array.';
                    continue;
                }

                $steps = [['program' => $command['program'], 'args' => $command['args'] ?? []]];
            }

            if (!is_array($steps) || $steps === []) {
                $errors[] = $label . '.steps must be a non-empty array.';
                continue;
            }

            $placeholders = [];

            foreach ($steps as $stepIndex => $step) {
                $stepLabel = sprintf('%s.steps[%s]', $label, (string) $stepIndex);

                if (!is_array($step) || !is_string($step['program'] ?? null)) {
                    $errors[] = $stepLabel . '.program is required and must be a program name such as "php" or "composer". '
                        . 'A path is not accepted: the panel resolves the program, and for "php" it resolves the version the account is on.';
                    continue;
                }

                foreach ((array) ($step['args'] ?? []) as $arg) {
                    if (!is_string($arg)) {
                        $errors[] = $stepLabel . '.args must be an array of strings.';
                        continue;
                    }

                    if (preg_match_all('/\{([a-z][a-z0-9_]*)\}/', $arg, $matches) > 0) {
                        foreach ($matches[1] as $placeholder) {
                            $placeholders[$placeholder] = $stepLabel;
                        }
                    }
                }
            }

            $params = $command['params'] ?? [];

            if (!is_array($params)) {
                $errors[] = $label . '.params must be an object keyed by parameter name.';
                $params = [];
            }

            foreach ($params as $paramName => $param) {
                $paramLabel = sprintf('%s.params.%s', $label, (string) $paramName);

                if (!is_array($param) || !is_string($param['type'] ?? null)) {
                    $errors[] = $paramLabel . '.type is required.';
                    continue;
                }

                $type = $param['type'];

                if (!in_array($type, self::PARAMETER_TYPES, true)) {
                    $errors[] = sprintf(
                        '%s.type is "%s". Use one of: %s. There is deliberately no free string type: a parameter a plugin can fill with anything is a command a plugin can rewrite.',
                        $paramLabel,
                        $type,
                        implode(', ', self::PARAMETER_TYPES)
                    );
                    continue;
                }

                if ($type === 'enum' && (!is_array($param['values'] ?? null) || $param['values'] === [])) {
                    $errors[] = $paramLabel . ' is an enum and must list its "values".';
                }

                if ($type === 'pattern' && !is_string($param['pattern'] ?? null)) {
                    $errors[] = $paramLabel . ' is a pattern and must declare its "pattern". The panel anchors it, so write the body only.';
                }
            }

            foreach ($placeholders as $placeholder => $where) {
                if (!isset($params[$placeholder])) {
                    $errors[] = sprintf(
                        '%s uses {%s}, which is not declared in %s.params. An undeclared placeholder would be left in the command line as literal text.',
                        $where,
                        $placeholder,
                        $label
                    );
                }
            }

            $timeout = $command['timeout'] ?? null;

            if ($timeout !== null && (!is_int($timeout) || $timeout < 1 || $timeout > 1800)) {
                $errors[] = $label . '.timeout must be an integer between 1 and 1800 seconds.';
            }

            $cwd = $command['cwd'] ?? 'required';

            if (!in_array($cwd, ['required', 'optional', 'none'], true)) {
                $errors[] = $label . '.cwd must be "required", "optional" or "none".';
            }

            if (array_key_exists('stdin', $command)) {
                $errors = [...$errors, ...self::validateStdin($label, $command['stdin'])];
            }

            foreach ($steps as $stepIndex => $step) {
                $program = is_array($step) ? ($step['program'] ?? null) : null;

                if (is_string($program) && !in_array($program, self::SERVER_PROGRAMS, true) && !in_array($program, $ownPrograms, true)) {
                    $errors[] = sprintf(
                        '%s.steps[%s].program is "%s", which is neither a program the panel runs (%s) nor one this manifest declares in "programs".',
                        $label,
                        (string) $stepIndex,
                        $program,
                        implode(', ', self::SERVER_PROGRAMS)
                    );
                }
            }
        }

        return $errors;
    }

    /**
     * A command's stdin: one JSON document, and a ceiling on its size.
     *
     * @return list<string>
     */
    private static function validateStdin(string $label, mixed $stdin): array
    {
        if (!is_array($stdin) || ($stdin['type'] ?? null) !== 'json') {
            return [$label . '.stdin must be an object with "type": "json". A JSON document is the only thing a command reads on stdin.'];
        }

        $unknown = array_diff(array_keys($stdin), ['type', 'max_bytes']);

        if ($unknown !== []) {
            return [sprintf('%s.stdin has keys the panel does not read: %s.', $label, implode(', ', $unknown))];
        }

        $max = $stdin['max_bytes'] ?? null;

        if ($max !== null && (!is_int($max) || $max < 1 || $max > self::STDIN_MAX_BYTES)) {
            return [sprintf('%s.stdin.max_bytes must be an integer between 1 and %d.', $label, self::STDIN_MAX_BYTES)];
        }

        return [];
    }

    /**
     * Programs the plugin ships for its own commands.
     *
     * The panel never runs them from the plugin directory: it copies the
     * approved bytes somewhere root owns and runs that copy, so a plugin
     * that could change its own files still could not change what runs in an
     * account. Only PHP scripts for now, run under the account's PHP.
     *
     * @param  array<mixed> $data
     * @return list<string>
     */
    private static function validatePrograms(array $data): array
    {
        if (!array_key_exists('programs', $data)) {
            return [];
        }

        $programs = $data['programs'];

        if (!is_array($programs) || ($programs !== [] && array_is_list($programs))) {
            return ['"programs" must be an object keyed by program name.'];
        }

        if (count($programs) > 8) {
            return ['"programs" may declare at most 8 programs.'];
        }

        $errors = [];

        foreach ($programs as $name => $program) {
            $label = sprintf('programs.%s', (string) $name);

            if (!is_string($name) || strlen($name) > 32 || preg_match(self::ID_PATTERN, $name) !== 1) {
                $errors[] = $label . ' must be named in lower-case kebab-case, at most 32 characters.';
                continue;
            }

            if (in_array($name, self::SERVER_PROGRAMS, true)) {
                $errors[] = sprintf('%s takes the name of a program the panel runs itself. Pick another name, so "%s" in a command keeps meaning the panel\'s.', $label, $name);
                continue;
            }

            if (!is_array($program)) {
                $errors[] = $label . ' must be an object with "kind", "path" and "label".';
                continue;
            }

            if (($program['kind'] ?? null) !== 'php-script') {
                $errors[] = $label . '.kind must be "php-script", run under the account\'s own PHP.';
            }

            $path = $program['path'] ?? null;

            if (!is_string($path) || $path === '' || str_starts_with($path, '/') || str_contains($path, '..')
                || preg_match('/^[A-Za-z0-9._\/-]+\.(php|phar)$/', $path) !== 1) {
                $errors[] = $label . '.path must be a .php or .phar file inside the plugin directory, relative to its root.';
            }

            $programLabel = $program['label'] ?? null;

            if (!is_string($programLabel) || trim($programLabel) === '' || mb_strlen($programLabel) > 80) {
                $errors[] = $label . '.label is required, at most 80 characters: it is what the administrator reads when approving it.';
            }

            $unknown = array_diff(array_keys($program), ['kind', 'path', 'label']);

            if ($unknown !== []) {
                $errors[] = sprintf('%s has keys the panel does not read: %s.', $label, implode(', ', $unknown));
            }
        }

        return $errors;
    }

    /**
     * The names a plugin declares for its background jobs, the events it
     * emits for other plugins and its webhooks: lower case, digits, dots,
     * dashes and underscores, as they appear in a URL and a hook name.
     *
     * @return list<string>
     */
    private static function validateNames(string $key, mixed $names): array
    {
        if ($names === []) {
            return [];
        }

        if (!is_array($names) || !array_is_list($names)) {
            return [sprintf('"%s" must be a list of names.', $key)];
        }

        $errors = [];

        foreach ($names as $index => $name) {
            if (!is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
                $errors[] = sprintf(
                    '%s[%d] must be 1 to 64 lower-case letters, digits, dots, dashes or underscores, starting with a letter or digit.',
                    $key,
                    $index,
                );
            }
        }

        if (count($names) !== count(array_unique(array_map('strval', array_filter($names, 'is_string'))))) {
            $errors[] = sprintf('"%s" names one of them twice.', $key);
        }

        return $errors;
    }

    /** @return list<string> */
    private static function validateScopes(mixed $scopes): array
    {
        if ($scopes === []) {
            return [];
        }

        if (!is_array($scopes)) {
            return ['"api.scopes" must be an array of scope strings.'];
        }

        $errors = [];

        foreach ($scopes as $scope) {
            if (!is_string($scope) || preg_match('/^(admin|client|reseller):[a-z0-9\-\/*]+:(read|write|execute)$/', $scope) !== 1) {
                $errors[] = sprintf(
                    'Scope "%s" is malformed. Use "<api>:<resource>:<read|write|execute>", for example "client:dns-records:write".',
                    is_string($scope) ? $scope : get_debug_type($scope)
                );
            }
        }

        return $errors;
    }

    /**
     * Hook subscriptions, normalised to objects with defaults applied.
     *
     * @return list<array{event: string, blocking: bool, timeout: int}>
     */
    public function hooks(): array
    {
        $hooks = $this->raw['hooks'] ?? [];
        $normalised = [];

        foreach (is_array($hooks) ? $hooks : [] as $hook) {
            if (is_string($hook)) {
                $hook = ['event' => $hook];
            }

            if (!is_array($hook) || !isset($hook['event'])) {
                continue;
            }

            $normalised[] = [
                'event' => (string) $hook['event'],
                'blocking' => (bool) ($hook['blocking'] ?? false),
                'timeout' => (int) ($hook['timeout'] ?? 5),
            ];
        }

        return $normalised;
    }

    /** @return list<string> the background jobs the plugin queues for itself */
    public function jobs(): array
    {
        return $this->names('jobs');
    }

    /** @return list<string> the events the plugin emits for other plugins */
    public function events(): array
    {
        return $this->names('events');
    }

    /** @return list<string> the webhooks the outside world may call */
    public function webhooks(): array
    {
        return $this->names('webhooks');
    }

    /** @return list<string> */
    private function names(string $key): array
    {
        $names = $this->raw[$key] ?? [];

        return is_array($names)
            ? array_values(array_filter($names, static fn ($name): bool => is_string($name) && preg_match(self::NAME_PATTERN, $name) === 1))
            : [];
    }

    /** @return list<string> */
    public function hookNames(): array
    {
        return array_map(static fn (array $hook): string => $hook['event'], $this->hooks());
    }

    public function subscribesTo(string $hook): bool
    {
        return in_array($hook, $this->hookNames(), true);
    }

    /** @return list<string> */
    public function scopes(): array
    {
        $scopes = Arr::get($this->raw, 'api.scopes', []);

        return is_array($scopes) ? array_values(array_map('strval', $scopes)) : [];
    }

    /**
     * Pages the panel puts in its navigation for this plugin.
     *
     * @return list<array{panel: string, slug: string, title: string, render: string, icon: ?string, group: ?string, path: ?string}>
     */
    /**
     * The commands this plugin declares, as written.
     *
     * What may actually run is the panel's approved copy of these, which can
     * be less: a version that adds a command runs nothing new until somebody
     * has read the change. Ask the panel with cli()->commands() when that
     * distinction matters.
     *
     * @return list<array<string, mixed>>
     */
    public function commands(): array
    {
        $commands = $this->raw['commands'] ?? [];

        return is_array($commands) ? array_values(array_filter($commands, 'is_array')) : [];
    }

    /**
     * @return list<string>
     */
    public function commandNames(): array
    {
        return array_values(array_filter(array_map(
            static fn (array $command): ?string => is_string($command['name'] ?? null) ? $command['name'] : null,
            $this->commands()
        )));
    }

    public function declaresCommand(string $name): bool
    {
        return in_array($name, $this->commandNames(), true);
    }

    /**
     * The programs this plugin ships for its commands, keyed by name.
     *
     * @return array<string, array{kind: string, path: string, label: string}>
     */
    public function programs(): array
    {
        $programs = $this->raw['programs'] ?? [];

        if (!is_array($programs)) {
            return [];
        }

        return array_filter(
            $programs,
            static fn (mixed $program, mixed $name): bool => is_string($name) && is_array($program),
            ARRAY_FILTER_USE_BOTH
        );
    }

    public function ui(): array
    {
        $ui = $this->raw['ui'] ?? [];
        $pages = [];

        foreach (is_array($ui) ? $ui : [] as $page) {
            if (!is_array($page) || !isset($page['slug'], $page['panel'])) {
                continue;
            }

            $pages[] = [
                'panel' => (string) $page['panel'],
                'slug' => (string) $page['slug'],
                'title' => (string) ($page['title'] ?? $page['slug']),
                'render' => (string) ($page['render'] ?? 'declarative'),
                'icon' => isset($page['icon']) ? (string) $page['icon'] : null,
                'group' => isset($page['group']) ? (string) $page['group'] : null,
                'path' => isset($page['path']) ? (string) $page['path'] : null,
            ];
        }

        return $pages;
    }

    /** @return list<string> */
    public function pageSlugs(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $page): string => $page['slug'],
            $this->ui()
        )));
    }

    /**
     * The slots this manifest declares, normalised.
     *
     * @return list<array<string, mixed>>
     */
    public function slots(): array
    {
        $slots = $this->raw['slots'] ?? [];
        $declared = [];

        foreach (is_array($slots) ? $slots : [] as $slot) {
            if (!is_array($slot) || !is_string($slot['slug'] ?? null)) {
                continue;
            }

            $declared[] = [
                'panel' => (string) ($slot['panel'] ?? ''),
                'position' => (string) ($slot['position'] ?? ''),
                'slug' => (string) $slot['slug'],
                'sort' => is_int($slot['sort'] ?? null) ? $slot['sort'] : 100,
                'cache' => is_int($slot['cache'] ?? null) ? $slot['cache'] : 60,
                'label' => is_string($slot['label'] ?? null) ? $slot['label'] : null,
            ];
        }

        return $declared;
    }

    /**
     * @return list<string>
     */
    public function slotSlugs(): array
    {
        return array_values(array_unique(array_map(
            static fn (array $slot): string => $slot['slug'],
            $this->slots()
        )));
    }

    /**
     * The theme this manifest offers, if any.
     *
     * @return array<string, mixed>|null
     */
    public function theme(): ?array
    {
        $theme = $this->raw['theme'] ?? null;

        if (!is_array($theme) || !is_string($theme['css'] ?? null)) {
            return null;
        }

        $panels = $theme['panels'] ?? ['admin', 'client', 'reseller'];

        return [
            'name' => is_string($theme['name'] ?? null) ? $theme['name'] : $this->id(),
            'css' => (string) $theme['css'],
            'panels' => is_array($panels) ? array_values(array_map('strval', $panels)) : [],
            'description' => is_string($theme['description'] ?? null) ? $theme['description'] : null,
        ];
    }

    /**
     * Pictures of the plugin, as declared. Empty when the manifest says
     * nothing - the panel then falls back to reading the plugin's
     * screenshots/ directory itself, which this SDK has no filesystem access
     * to assume the layout of.
     *
     * @return list<array{path: string, dark: ?string, caption: ?string}>
     */
    public function screenshots(): array
    {
        $screenshots = $this->raw['screenshots'] ?? [];

        if (!is_array($screenshots)) {
            return [];
        }

        $parsed = [];

        foreach ($screenshots as $screenshot) {
            $path = is_string($screenshot) ? $screenshot : (is_array($screenshot) ? ($screenshot['path'] ?? null) : null);

            if (!is_string($path) || $path === '') {
                continue;
            }

            $dark = is_array($screenshot) ? ($screenshot['dark'] ?? null) : null;
            $caption = is_array($screenshot) ? ($screenshot['caption'] ?? null) : null;

            $parsed[] = [
                'path' => $path,
                'dark' => is_string($dark) && $dark !== '' ? $dark : null,
                'caption' => is_string($caption) && trim($caption) !== '' ? trim($caption) : null,
            ];
        }

        return $parsed;
    }

    /**
     * The plugin's own root directory, or null for a manifest built from an
     * array in a test.
     *
     * Where a plugin reads a file it ships rather than one the panel wrote:
     * a provisioning script an operator is told to run, a dashboard to import,
     * a default configuration. The writable directories the panel provisions
     * are Config::path() instead, and nothing under here should be written to:
     * an update replaces it.
     */
    public function directory(): ?string
    {
        if ($this->path === null) {
            return null;
        }

        // Resolved, because this ends up in front of an operator as a path to
        // type: a manifest found from public/index.php would otherwise give
        // them ".../public/../provision/install.sh" to copy.
        $directory = dirname($this->path);
        $resolved = realpath($directory);

        return $resolved === false ? $directory : $resolved;
    }

    public function entrypoint(): string
    {
        return (string) Arr::get($this->raw, 'runtime.entrypoint', 'public/index.php');
    }

    public function transport(): string
    {
        return (string) Arr::get($this->raw, 'runtime.transport', 'http');
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->raw, $key, $default);
    }

    /**
     * What the plugin reports to the panel's health probe. Contains nothing
     * secret: it is served before the request is authenticated.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'version' => $this->version,
            'contract' => self::CONTRACT,
            'hooks' => $this->hooks(),
            'ui' => $this->ui(),
            'slots' => $this->slots(),
            'theme' => $this->theme(),
            'transport' => $this->transport(),
        ];
    }
}
