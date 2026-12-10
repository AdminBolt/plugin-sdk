# plugin.json

The one file the panel reads before it trusts a plugin. Validate it with
`bolt-plugin validate`, or point your editor at
[`schema/plugin.schema.json`](../schema/plugin.schema.json) for completion and
inline errors.

## Identity

| Field | Required | Notes |
| --- | --- | --- |
| `id` | yes | Lower-case kebab-case. Becomes the directory name, the API key label and the hook route, so it cannot contain spaces, dots or slashes. |
| `name` | yes | Shown to the operator. |
| `version` | yes | Semantic version. The panel compares it to decide whether an update is available. |
| `description` | no | One line, shown on the plugin card. |
| `author` | no | `name`, `email`, `url`. |
| `license` | no | SPDX identifier, for example `MIT` or `GPL-3.0-or-later`, at most 64 characters. Shown on the screen where the administrator approves the plugin, or that it names none. |
| `terms` | no | An `https` address of your own terms of use. Linked on the same screen, which tells the administrator that installing means accepting them. Anything other than `https` is ignored. |
| `homepage` | no | Where to file a bug. |
| `support` | for the store | Where administrators get help: an `https://` address or an email address. The store and the panel show it as **Get help**; the store asks for it before a plugin is published. Plugins built by AdminBolt are supported by AdminBolt. |
| `icon` | no | Heroicon name, for example `heroicon-o-globe-alt`, or the plugin's own image, for example `icon.png`: a square png, jpg, webp, avif or gif inside the plugin, 256×256 is plenty. Not SVG, for the reason screenshots are not. |

## What it uses

The plugin card shows how much disk, memory and processor each plugin uses,
and how much its disk grew over the last 30 days. The panel measures every
installed plugin once a day, and when an administrator presses *Measure now*.

Disk counts the plugin's own directory (with `var/data`) and what its
**backup** step saved for the server backup. A plugin that keeps data
elsewhere says where, so that counts too:

```json
"usage": {
    "paths": ["/usr/local/bolt/apps/matomo"],
    "databases": ["bolt_matomo"]
}
```

| Field | Notes |
| --- | --- |
| `usage.paths` | Up to ten directories, each inside `/usr/local/bolt/`, `/var/lib/`, `/var/log/`, `/var/cache/`, `/opt/` or `/srv/`. Plain absolute paths: no `..`, no spaces. Anything else is ignored. |
| `usage.databases` | Up to ten MariaDB database names, letters, digits and `_`. |

Memory and processor are those of the processes running as the plugin's own
user, its PHP-FPM pool. Work it hands to another user, such as an application
it installed for the web server, is not counted.

## How it is listed

The plugin list is a shelf an operator browses before they install anything,
so these two fields decide where a plugin is found and what it looks like
there.

| Field | Required | Notes |
| --- | --- | --- |
| `category` | no | One of `appearance`, `security`, `backups`, `monitoring`, `email`, `domains`, `development`, `performance`, `automation`, `billing`, `integrations`, `other`. It becomes the tab the plugin is found under. A word the panel does not know is filed under `other` rather than refused. A plugin that ships only a theme and says nothing is filed under `appearance`. |
| `screenshots` | no | Up to six pictures shipped inside the plugin. Either a path or `{ "path": ..., "dark": ..., "caption": ... }`. |

```json
"category": "development",
"screenshots": [
    "screenshots/admin-overview.png",
    { "path": "screenshots/client-deploy.png", "caption": "A deploy, step by step" }
]
```

A screenshot is a file inside the plugin: `png`, `jpg`, `webp`, `avif` or
`gif`, with a relative path that stays inside the plugin directory. Not SVG,
which can carry script, and never a remote URL - the panel serves these
itself rather than sending every administrator's browser to fetch an address
a manifest chose.

`path` is what an operator on the panel's light appearance sees. Add `dark`
to show something else - usually the same screenshot taken against a dark
background - to an operator who has switched to dark. Leave `dark` out and
`path` is shown either way:

```json
"screenshots": [
    { "path": "screenshots/light/dashboard.png", "dark": "screenshots/dark/dashboard.png", "caption": "The dashboard" }
]
```

Say nothing and the panel still looks. It reads, in order:

1. `screenshots/light/` and `screenshots/dark/`, paired by filename - so
   `screenshots/light/dashboard.png` and `screenshots/dark/dashboard.png`
   become one entry with both appearances, and a file that exists on only one
   side is shown on both rather than dropped.
2. Failing that, a flat `screenshots/` directory, shown as-is on every
   appearance.
3. Failing that, a single `screenshot.png` or `preview.png` at the plugin
   root.

A theme should have at least one screenshot, ideally one of each appearance.
The panel draws it as the card, because what a theme is cannot be written in
a sentence.

Who wrote a plugin is not read from the manifest. The panel badges what it
built itself from a list it ships, and everything else as community work, so
an `author` of "AdminBolt" in somebody else's plugin.json vouches for nothing.

### Which panel a screenshot shows

Start each file name with the panel it shows: `admin-`, `reseller-` or
`client-`, for example `screenshots/light/admin-settings.png` or
`screenshots/client-dashboard.png` (`_` or `.` after the word works too).
A plugin often adds to more than one panel and the pictures look alike, so
the plugin store groups a listing's screenshots into Admin panel, Reseller
panel and Client panel, in that order, and names the panel under each
picture. A file without one of those words is shown last, under More.

The official `scripts/publish.sh` uploads each screenshot to the store with
the panel read from its file name. A script of your own sends it as the
`panel` field of the upload; see [plugin-structure.md](plugin-structure.md).

## Compatibility

| Field | Notes |
| --- | --- |
| `sdk` | Composer constraint on `adminbolt/plugin-sdk`, for example `^1.0`. |
| `panel` | Minimum panel version, for example `>=1.9.0`. The panel refuses to install a plugin that asks for more than it is. |

Set `panel` whenever the plugin subscribes to a hook that was added in a
particular release. Without it the install succeeds and the hook never fires,
which is a much worse failure than a refused install.

How long what a plugin relies on keeps working on newer panels is in the
[compatibility promise](compatibility.md).

## `requires`

What the plugin needs from the server. The panel checks it before it
downloads a release, again once the archive is unpacked, and before the
install screen runs anything, and refuses with the reason on the plugin's
card. An install script then never starts on a server it cannot finish on.

```json
"requires": {
    "os": ["rhel >=9", "ubuntu >=22.04"],
    "webserver": ["apache", "litespeed"],
    "memory_mb": 512,
    "disk_mb": 1024
}
```

| Field | Notes |
| --- | --- |
| `os` | Distributions it runs on: `almalinux`, `rocky`, `centos`, `cloudlinux`, `debian`, `ubuntu`, or `rhel` for any Red Hat compatible one. Each may be followed by a version constraint, such as `rhel >=9`. |
| `webserver` | The web servers that serve the customers' sites it works with: `apache`, `litespeed`, `openlitespeed`. The panel itself always runs behind its own nginx, so a plugin's own pages need nothing here. |
| `memory_mb` | Memory that has to be free when it is installed or updated, in MB. |
| `disk_mb` | Disk space that has to be free where plugins are kept, in MB. Count what the install script downloads and unpacks. |
| `plugins` | Other plugins it needs installed, by id, each with a version constraint (`"*"` for any): `{"matomo": ">=1.2"}`. A list of ids means any version. |

Every field is optional, and one left out asks for nothing. The PHP version is
`runtime.php`, checked against the PHP the panel and its plugins run on.
What the panel cannot read on a server, such as an unknown distribution, is
not held against the plugin. Once a plugin is running it is not switched off
because memory or disk ran low later.

### `conflicts`

Plugins it cannot run next to, by id:

```json
"conflicts": ["other-analytics"]
```

Either side saying so is enough: a plugin installed first that lists the
newcomer blocks it too. Until what it needs is installed and nothing it
conflicts with is, the panel refuses to download or install it and says why
on its card. Switching off or removing a plugin others need is allowed, and
the dialog names the plugins that stop working.


## `runtime`

| Field | Required | Notes |
| --- | --- | --- |
| `entrypoint` | yes | The PHP file the panel serves or executes, relative to the plugin root. Cannot contain `..`. |
| `transport` | no | `http` (default) or `cli`. See [plugin-structure.md](plugin-structure.md). |
| `php` | no | Constraint such as `^8.2` on the panel's PHP, which plugins run on. Checked before install and update, with `requires`. |
| `listen` | no | Unix socket path or `127.0.0.1:port`. The panel assigns one if omitted; let it. |
| `user` | no | System user to run as. The panel creates a dedicated unprivileged user by default and refuses root. |
| `memory_limit` | no | For example `128M`. |

## `api.scopes`

What the plugin's API key may reach, as `<api>:<resource>:<read|write|execute>`:

```json
"api": {
    "scopes": [
        "client:domains:read",
        "client:dns-records:write",
        "admin:hosting-accounts:read"
    ]
}
```

The panel mints the key with exactly these endpoints and nothing else. These
are shown to the administrator approving the install, so ask for the minimum.

`execute` is its own access level, used by `client:cli:execute`, because
running programs in somebody's account is not a write and an approval screen
that called it one would have misinformed the only person it exists for.

## `hooks`

```json
"hooks": [
    "domain.created",
    { "event": "domain.creating", "blocking": true, "timeout": 5, "on_failure": "open" }
]
```

| Field | Default | Notes |
| --- | --- | --- |
| `event` | required | A name from the [catalogue](hooks.md). An unknown one fails validation. |
| `blocking` | `false` | Only the seven hooks that run inside an operation may block. |
| `timeout` | `5` | Seconds, 1 to 30. A blocking hook holds up a user-facing operation, so the panel caps it. |
| `on_failure` | `open` | `open` proceeds when the plugin fails, `closed` aborts the operation. |

The panel only delivers hooks the manifest declares. A handler for anything
else never runs, and the SDK logs a warning at startup saying so.

Another plugin's event is declared here too, as `<plugin-id>:<event>`, such
as `"acme-backup:backup.finished"`. See [events between plugins](runtime.md#events-between-plugins).

## `jobs`, `events` and `webhooks`

```json
"jobs": ["import-zone", "rebuild-index"],
"events": ["backup.finished"],
"webhooks": ["provider"]
```

The names of the plugin's [background jobs](runtime.md#background-jobs), the
[events it emits](runtime.md#events-between-plugins) for other plugins, and
the [webhooks](runtime.md#webhooks) the outside world may call. The panel
refuses a job, an event or a webhook call for a name not listed.

Each name is lower-case letters, digits, dots, dashes and underscores,
starts with a letter or digit, and is at most 64 long; at most 50 in each
list. A name listed twice fails validation. The SDK warns at startup about a
declared job or webhook with no handler, and a handler for one not declared.

## `settings`

Rendered by the panel as a form, stored encrypted, handed back through
`runtime.json`.

```json
"settings": [
    { "key": "api_token", "type": "secret", "label": "API token", "required": true },
    { "key": "mode", "type": "select", "label": "Mode", "default": "proxy",
      "options": { "proxy": "Proxied", "dns_only": "DNS only" } }
]
```

Types: `string`, `secret`, `bool`, `int`, `select`, `text`, `url`.

A `secret` is write-only in the panel UI and must not declare a `default`.

## `commands`

The programs a plugin may run in an account. An administrator approves these
by name and by argument, and the panel builds every command line from its own
copy of them.

```json
"commands": [
    {
        "name": "artisan",
        "label": "Run an Artisan command",
        "program": "php",
        "args": ["artisan", "{command}", "--no-interaction"],
        "params": {
            "command": { "type": "enum", "values": ["migrate:status", "optimize"] }
        },
        "cwd": "required",
        "timeout": 120
    }
]
```

| Field | Default | Notes |
| --- | --- | --- |
| `name` | required | Lower-case kebab-case. What the plugin passes to `cli()->run()`. |
| `label` | the name | What the administrator reads on the approval screen. |
| `program` | | A program name such as `php` or `composer`, never a path. Shorthand for a one-entry `steps`. |
| `args` | `[]` | The argument template. `{name}` placeholders must be declared in `params`. |
| `steps` | | Several programs run in order, stopping at the first non-zero exit. Up to twelve. |
| `params` | `{}` | Typed values the plugin supplies at runtime. |
| `cwd` | `required` | `required`, `optional` or `none`: whether the caller names a directory inside the account home. |
| `timeout` | `60` | Seconds, up to 1800. |
| `async` | `false` | Run it as a job the plugin polls, for anything that outlives a request. |
| `stdin` | | `{"type": "json", "max_bytes": 65536}`: the command reads a JSON document the plugin sends as `input`. |

Parameter types are `enum`, `path`, `token`, `pattern` and `int`. There is no
free string type, and no value may begin with a hyphen.

Declaring commands without `client:cli:execute` fails validation: none of them
could run, and the scope is what the administrator actually approves.

Full detail, including what the panel checks before it spawns anything, is in
[commands.md](commands.md).

## `programs`

Programs the plugin ships for its own commands, keyed by the name a command's
`program` uses:

```json
"programs": {
    "wpp": { "kind": "php-script", "path": "runtime/wpp.phar", "label": "WP Pilot site runtime" }
}
```

| Field | Notes |
| --- | --- |
| `kind` | `php-script`: run under the account's own PHP. The only kind. |
| `path` | A `.php` or `.phar` file inside the plugin directory, relative to its root. |
| `label` | What the administrator reads when approving it. |

At most eight. A name may not be one the panel runs itself (`php`,
`composer`, `git`, `npm`, `node`, `tail`, `find`). The panel runs a copy of
the approved bytes, never the file in the plugin directory, and a changed file
needs approving again. See [commands.md](commands.md#programs-a-plugin-ships).

## `provision`

Scripts that set the server up for the plugin, run as root by the panel.
A plugin runs as an unprivileged user, so anything that needs a package, a
system service or a firewall port goes here instead:

```json
"provision": {
    "install":   { "script": "provision/install.sh",   "args": ["{edition}", "{port}"], "timeout": 900 },
    "update":    { "script": "provision/update.sh",    "timeout": 600 },
    "uninstall": { "script": "provision/uninstall.sh", "args": ["{port}", "false"], "timeout": 300 }
}
```

| Field | Default | Notes |
| --- | --- | --- |
| `script` | required | A `.sh` file inside the plugin. It runs with bash, as root, from the plugin's directory. |
| `args` | `[]` | Plain values, or `{setting}` to pass the value of one of the plugin's [settings](#settings). |
| `timeout` | `900` | Seconds, 10 to 3600. The script is stopped after it. |
| `label` | | What the administrator reads. Required on an action. |

When they run:

- **install** once an administrator installs the plugin, and again when they press *Run setup again* on its card.
- **update** after an update to a new version, and after an administrator rolls the plugin back to the version it had before. Write it so it also works going back: it runs the older version's script, against data the newer one may already have changed.
- **uninstall** before the panel deletes the plugin's files. The uninstall goes ahead whatever it returns. When the administrator keeps the plugin's data, **backup** runs first, so uninstall may drop what backup saved. The script gets `BOLT_KEEP_DATA` in its environment: `1` when the administrator chose to keep the plugin's data, `0` when everything is to go. With `1`, leave alone what outlives the plugin, such as its database. No other step gets the variable.
- **backup** before every scheduled server backup. See [Backup and restore](#backup-and-restore).
- **restore** after a server restore, right after **install**, and after the install of a plugin whose data was kept when it was removed. See [Backup and restore](#backup-and-restore).
- **any other key** is an action: a button under *Server setup* that an
  administrator presses, after a confirmation. The name is lower-case letters,
  digits and hyphens, up to 16 characters, and the `label` is the button. The
  plugin itself can never run one.

```json
"reset-admin": { "script": "provision/reset-admin.sh", "label": "Reset the Grafana admin sign-in", "timeout": 120 }
```

### Backup and restore

The panel's server backup already takes the plugin's own directory, `var/`
included, and the panel database that holds its approval and settings. What a
plugin keeps anywhere else is its own to back up: Matomo's statistics live in
a MariaDB database, and without these two steps a server restored from a
backup, or moved to a new machine, comes back with Matomo installed and every
visit gone.

```json
"backup":  { "script": "provision/backup.sh",  "timeout": 1800 },
"restore": { "script": "provision/restore.sh", "timeout": 1800 }
```

Both get `BOLT_BACKUP_DIR` in their environment: a directory only root can
read, and the only place the backup takes from.

- **backup** writes everything it needs into `BOLT_BACKUP_DIR`, which is empty
  when it starts. It runs before every scheduled server backup, and when an
  administrator runs `bolt:backup-server-config`. If it fails, the backup
  keeps the data from its last successful run and the administrators are told.
- **restore** reads it back. It runs after a server restore, on the same
  server or on a new one, and always after **install**, so whatever install
  sets up (the application, a database user, a web server entry) is there
  first. It runs only when the backup holds data for the plugin.

The same two steps carry a plugin's data through its removal. An
administrator who removes a plugin chooses to keep its data or delete
everything, and can download it first. Keeping it runs **backup**, then
**uninstall**, and sets aside both `BOLT_BACKUP_DIR` and the plugin's own
`var/data`, together with its settings. Installing the plugin again, in any
version, puts `var/data` and the settings back before **install** runs, and
runs **restore** after it. So a plugin that keeps data elsewhere needs nothing
more than these two steps for its data to survive being removed.

Write both to be run again: a restore can be repeated with
`bolt:restore-plugin-data`. Keep what goes into the backup to what cannot be
made again: a database dump and a config file, not the application's own
code, which install downloads.

```bash
# provision/backup.sh
set -euo pipefail
mysqldump --single-transaction bolt_example > "$BOLT_BACKUP_DIR/database.sql"
cp /usr/local/bolt/apps/example/config.ini "$BOLT_BACKUP_DIR/"
```

### Handing the administrator a secret

What a script prints is kept in the plugin's own `var/logs`, which the plugin
can read, so a password never goes there. The panel gives every run a
`BOLT_SECRET_FILE` in its environment instead: a path in a directory only root
can read. Whatever the script writes to it, up to 4 KB, the panel collects
after a successful run, deletes from the disk and shows once, to
administrators, on that run under *Server setup*, until one of them presses
*Forget it*.

```bash
umask 077
printf 'Sign in as admin with %s\n' "$PASSWORD" > "$BOLT_SECRET_FILE"
```

The approval screen shows each script with its SHA-256, and the approval is
recorded against that hash. A script that changes, even under the same name
and version, keeps the plugin switched off until somebody approves it again,
and the root shell checks the hash once more immediately before it runs.

Write them to be run more than once: check before each step, as a
re-run after a failure is the normal way to recover. Everything the script
prints is kept and shown to the operator under *Server setup* on the
plugin's card, so say what you are doing and why a step failed. Exit
non-zero on failure.

A setting passed as an argument is held to letters, digits and
`. _ : / @ + = , -`; anything else fails the run rather than reaching the
shell.

## `ui`

Pages the panel renders for the plugin, served by the plugin itself and
embedded in the panel's navigation.

```json
"ui": [
    { "panel": "client", "slug": "backups", "title": "Backups",
      "icon": "heroicon-o-archive-box" }
]
```

| Field | Default | Notes |
| --- | --- | --- |
| `panel` | required | `admin`, `client` or `reseller`. The panel enforces it: a page declared for admin is not routable from the client area. |
| `slug` | required | Lower-case kebab-case. Becomes part of the panel URL. |
| `title` | required | The navigation entry. |
| `icon` | no | A Heroicon name. |
| `group` | no | The navigation group to sit under. |
| `render` | `declarative` | `declarative` means the plugin describes the page and the panel draws it. `iframe` means the plugin serves a built front end, which the panel embeds. |
| `sort` | no | Order within the group. |

The panel passes the signed identity of the viewer, so the page knows which
account it is being viewed for without trusting a query parameter.

## `slots`

Places in the panel's own layout where the plugin draws something, as opposed
to pages a customer navigates to. Full treatment in [slots.md](slots.md).

```json
"slots": [
    { "panel": "client", "position": "sidebar.nav.end",
      "slug": "policy-note", "label": "A note under the navigation", "cache": 120 }
]
```

| Field | Default | Notes |
| --- | --- | --- |
| `panel` | required | `admin`, `client` or `reseller`. Who sees it. |
| `position` | required | One of the 62 names in `SlotPosition`, for example `footer` or `sidebar.nav.end`. They are the panel's own names, so they survive a change of view layer. |
| `slug` | required | Lower-case kebab-case. What the slot handler is registered under. |
| `label` | no | What the install screen calls it. Without one an administrator reads the Filament identifier. |
| `sort` | `100` | Order among this plugin's own slots in the same position. |
| `cache` | `60` | Seconds the panel may reuse the answer, 3600 at most. A slot renders on pages that have nothing to do with the plugin, so `0` means a round trip on every request in the panel. |

## `theme`

A stylesheet the plugin offers the panel to wear. Full treatment in
[themes.md](themes.md).

```json
"theme": {
    "name": "Sharp",
    "description": "Square corners, hairline borders, no soft shadows.",
    "css": "dist/theme.css",
    "panels": ["admin", "client"]
}
```

| Field | Default | Notes |
| --- | --- | --- |
| `name` | required | What an operator picks from the plugins list. |
| `css` | required | The stylesheet, relative to the plugin root. Must be a `.css` file inside the plugin; the panel serves it as `text/css` and serves nothing else. |
| `panels` | all three | Which panels it repaints. |
| `description` | no | One line about the look, on the install screen. |

A plugin that ships only a theme needs no `runtime` block: there is no
listener to call and no credentials to hold.

## A complete example

```json
{
    "$schema": "https://raw.githubusercontent.com/AdminBolt/plugin-sdk/main/schema/plugin.schema.json",
    "id": "cloudflare-dns",
    "name": "Cloudflare DNS",
    "version": "1.0.0",
    "description": "Mirrors panel DNS zones into Cloudflare.",
    "author": { "name": "AdminBolt", "url": "https://adminbolt.com" },
    "license": "MIT",
    "sdk": "^1.0",
    "panel": ">=1.9.0",
    "runtime": { "php": "^8.2", "entrypoint": "public/index.php", "transport": "http" },
    "api": { "scopes": ["client:dns-records:read", "client:domains:read"] },
    "hooks": [
        "domain.created",
        "dns_record.created",
        "dns_record.updated",
        "dns_record.deleted",
        "plugin.configured"
    ],
    "settings": [
        { "key": "api_token", "type": "secret", "label": "Cloudflare API token", "required": true },
        { "key": "proxied", "type": "bool", "label": "Proxy records through Cloudflare", "default": false }
    ],
    "ui": [
        { "panel": "admin", "slug": "cloudflare", "title": "Cloudflare" }
    ],
    "slots": [
        { "panel": "admin", "position": "footer", "slug": "sync-state",
          "label": "Cloudflare sync state in the footer" }
    ]
}
```
