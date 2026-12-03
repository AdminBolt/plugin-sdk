# Testing a plugin

`FakePanel` is the panel, as a plugin's own tests need it: something that
drives the plugin, and something that answers the plugin's calls. Every
delivery goes through the plugin's real runtime, signed, verified, routed and
answered, so a test exercises the same path a real panel does.

```php
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Testing\FakePanel;

$panel = FakePanel::for(__DIR__ . '/../plugin.json', settings: ['api_key' => 'k']);
MyPlugin::register($panel->plugin());   // however the plugin wires its handlers

$panel->on('GET', '/client/domains', ['data' => [['id' => 1, 'domain' => 'example.com']]]);

$result = $panel->hook(Hook::DOMAIN_CREATED, ['id' => 1, 'domain' => 'example.com'], account: 'acme');

self::assertTrue($result->ok());
```

`for()` takes the path to `plugin.json` or a `Manifest`, the settings as the
operator would have filled them in, and optionally the panel version the
plugin is told about. The plugin gets a data directory of its own, removed by
`cleanup()` or when the object goes away.

## Answering the plugin's calls

`on($method, $url, $answer, $status = 200)` answers a call the plugin makes.
The URL is a path under the panel's API (`/client/domains`,
`/hosting-accounts`) or a whole URL for anything else
(`https://api.vendor.test/v1/zones`). `*` matches within one path segment
and `**` matches anything; the query string is ignored. The newest matching
stub wins, so a test can override one from `setUp()`.

The answer is an array (sent as JSON), a string, an `HttpResponse`, a
`TransportException` (nothing answered at all), or a callable that gets the
request and returns any of those:

```php
$panel->on('POST', 'https://api.vendor.test/v1/*', fn (array $request) => ['id' => $request['json']['zone']]);
$panel->on('GET', 'https://api.vendor.test/**', new TransportException('Connection refused'));
```

A call nothing answers fails with a message that names it ("Nothing answers
GET https://panel.test/api/hosting-accounts"), rather than an empty 200 the
plugin misreads.

The panel's own endpoints for plugins answer by themselves, kept in memory:
account grants, bell notifications, secrets, background jobs and events. A
job or event the manifest does not declare is refused with 422, as the panel
refuses it.

## Driving the plugin

| Call | Returns | |
| --- | --- | --- |
| `hook($name, $payload, account:, actor:, attempt:)` | `HookResult` | `ok()`, `rejected()`, `failed()`, `$message`, `$mutations`, `$data` |
| `page($slug, account:, panel:, params:, locale:)` | `PageResult` | `heading()`, `contains($text)`, `components($type)`, `actions()`, `rows()` |
| `action($slug, $action, input:, arguments:, account:)` | `ActionResult` | `message()`, `level()`, `errors()`, `redirect()`, `refreshes()`, `page()` |
| `webhook($name, $body, $headers, method:, query:, ip:)` | `WebhookResult` | `$status`, `$body`, `$contentType`, `json()` |
| `health()` | `{status, message}` or null | null when the plugin has no check of its own |
| `runJobs($limit = 100)` | list of `HookResult` | runs queued jobs, including ones queued while running |
| `post($path, $body, $headers)` | `RuntimeResult` | a raw, already signed request, for what the helpers would not send |
| `sign($body)` | headers | the signature headers for a body |

`account: 'acme'` makes a delivery for that account, the way the panel's
would be: the plugin's `clientFor()` then calls the client API as `acme`,
with a grant the fake panel recognises.

## Looking at what happened

| Call | |
| --- | --- |
| `requests($method, $url)` | the calls the plugin made, oldest first, with `json` decoded; filtered like `on()` |
| `notifications()` | bell notifications: `account` null for the administrators' |
| `secrets($account = null)` | what the panel holds for the plugin, or for one account |
| `putSecret($name, $value, $account)` | seed one, as if kept earlier |
| `jobs()` | jobs queued and not run yet, with `account`, `name`, `data`, `delay` |
| `events()` | events the plugin emitted |
| `account($username)` | the id and grant the panel uses for an account |

## Examples

A page action with a modal form:

```php
$done = $panel->action('zones', 'purge', input: ['confirm' => true], arguments: ['zone' => 'example.com'], account: 'acme');
self::assertSame('Purged example.com.', $done->message());

$refused = $panel->action('zones', 'purge', account: 'acme');
self::assertSame(['confirm' => ['Confirm first.']], $refused->errors());
```

A job that queues another:

```php
$panel->plugin()->client('acme', 'grant-acme')->jobs()->dispatch('import', ['zone' => 'a.example']);

$results = $panel->runJobs();

self::assertTrue($results[0]->ok());
self::assertSame([], $panel->jobs());
```

A webhook that checks its caller:

```php
$body = '{"event":"charge.paid"}';
$good = $panel->webhook('provider', $body, ['X-Signature' => 'sha256=' . hash_hmac('sha256', $body, 'shared')]);
$bad = $panel->webhook('provider', $body, ['X-Signature' => 'sha256=nope']);

self::assertSame(200, $good->status);
self::assertSame(403, $bad->status);
```

## Lower level

`FakeHttpClient` answers from a queue and records what it was asked, for a
test that only needs one or two answers and no panel at all. See
[plugin structure](plugin-structure.md#testing-a-plugin).

`bolt-plugin hook <name> --payload='{...}'` signs and delivers a fixture to a
running plugin, which is the fastest way to see a handler run for real.
