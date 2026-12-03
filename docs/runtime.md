# Jobs, events, webhooks and health

Four things a plugin gets from the panel instead of building them itself:
a queue for work that takes longer than a hook, a way to tell other plugins
what happened, an address the outside world can call, and a line on its card
saying how it is doing.

Each needs a panel recent enough to know about it. On an older one the
calls answer 404 and the rest of the plugin keeps working; a plugin that
cannot do without them says so with `panel` in its manifest.

## Background jobs

A hook gives a handler a few seconds. Anything longer, an import, a resync, a
report, goes into the panel's queue as a job the plugin runs for itself.

```json
"jobs": ["import-zone"],
"api": { "scopes": ["admin:plugin-jobs:write", "client:plugin-jobs:write"] }
```

```php
use AdminBolt\Plugin\Jobs\Job;

$plugin->job('import-zone', function (Job $job) use ($plugin) {
    $zone = $job->data('zone');
    $client = $plugin->clientFor($job);   // the account it was queued for

    // ... the work ...
});

// From a hook, a page action, another job:
$plugin->clientFor($request)->jobs()->dispatch('import-zone', ['zone' => 'example.com']);
$plugin->admin()->jobs()->dispatch('rebuild-index', delay: 300);
```

`dispatch()` returns the job's id, which is also its delivery id in the
panel's log. A job queued through `clientFor()` carries that account, and the
handler acts for it the same way a hook handler does; one queued through
`admin()` carries none.

The panel delivers the job to the plugin that queued it and to no other, as
the hook `plugin.job`. A plugin never declares that hook: declaring a job
under `"jobs"` is enough. What the handler has:

| | |
| --- | --- |
| Time | the job timeout, two minutes unless the operator changed it |
| Retries | throwing, or returning `HookResponse::error()`, runs it again after 10 s, 1 min, 5 min and 15 min, then parks it on the panel's deliveries page |
| `attempt()` | 1 on the first run |
| `id()` | the same on every attempt, for a handler that must not do the work twice |

A failing job is the plugin's own business: unlike a failing hook delivery,
it never counts toward the panel switching the plugin off.

**Limits.** `data` is at most 64 KB as JSON and `delay` at most a day. A
plugin may queue 600 jobs an hour, and no more while 1000 of its jobs wait to
run; past either the call answers 429. The job name must be one the manifest
declares, or the call answers 422.

Both scopes are shown to the administrator as low risk. The client one is
refused for an account whose plan does not give the plugin.

## Events between plugins

A plugin tells other plugins that something happened in it; the ones that
care subscribe to it like any hook.

The plugin that emits declares the event:

```json
"events": ["backup.finished"],
"api": { "scopes": ["admin:plugin-events:write"] }
```

```php
$plugin->emit('backup.finished', ['account' => 'acme', 'size' => 734003200]);
```

A plugin that listens declares it under `"hooks"` as `<plugin-id>:<event>`:

```json
"hooks": ["acme-backup:backup.finished"]
```

```php
$plugin->on('acme-backup:backup.finished', function (HookRequest $hook) {
    $size = $hook->payload('data.size');
    // ...
});
```

The payload is `{"plugin": "acme-backup", "event": "backup.finished", "data": {...}}`.
Delivery goes through the hook queue, like any notification hook: after the
call returns, retried on failure, in each listener's delivery log. An event is
never blocking.

The panel always sends the event under the emitter's own id, so a plugin can
only speak for itself, and only events its manifest declares (anything else
answers 422). Up to 600 an hour. The emitter does not learn who listened;
nobody listening is not an error.

Event names, like job and webhook names, are lower-case letters, digits,
dots, dashes and underscores, starting with a letter or digit, at most 64.

## Webhooks

A payment provider confirming a charge, a DNS host reporting a change: calls
from outside that a plugin has to answer. The plugin never listens on the
network for them. The panel takes the call on its own public address and
hands it to the plugin inside a signed request.

```json
"webhooks": ["provider"]
```

```php
use AdminBolt\Plugin\Webhook\WebhookRequest;
use AdminBolt\Plugin\Webhook\WebhookResponse;

$plugin->webhook('provider', function (WebhookRequest $request) use ($plugin) {
    $secret = $plugin->admin()->secrets()->get('provider.webhook_secret');

    if ($secret === null || !$request->verifyHmac($secret, 'X-Signature', prefix: 'sha256=')) {
        return WebhookResponse::refuse();
    }

    $event = $request->json();
    // ... start the work, or queue a job for it ...

    return WebhookResponse::json(['received' => true]);
});

// The address to give the provider:
$url = $plugin->webhookUrl('provider');   // https://panel.example.com/plugin-webhooks/acme-pay/provider
```

**Anyone can call that URL.** The panel vouches only that it forwarded the
call, not who made it. Checking the caller's own signature, as above, is the
handler's job, and an unsigned webhook should do nothing a stranger could
abuse.

What the handler gets:

| Method | |
| --- | --- |
| `body()` | the raw body, byte for byte, binary included |
| `json()` | the body decoded, or `[]` |
| `header($name)` | a request header, any case |
| `query($key)` | a query string parameter |
| `$method`, `$ip`, `$receivedAt` | how, from where and when it was called (properties) |
| `verifyHmac($secret, $header, $algorithm, $prefix)` | a constant-time check of the common HMAC scheme |

What goes back: `WebhookResponse::ok()` (200, empty), `json($data, $status)`,
`text($body, $status)` or `refuse($status = 403)`. A handler that returns
nothing answers 200; one that throws answers 500, which tells most providers
to try again. The panel serves the answer as JSON or plain text only, with a
policy that stops a browser from running anything in it, because it comes
from the panel's own origin.

**Limits.** The handler has 15 seconds; do the work in a job. The body is at
most 1 MB. Each caller IP may call a plugin's webhooks 120 times a minute.
The panel drops its own cookies and CSRF headers before handing the call
over. An unknown plugin, an inactive one and an undeclared webhook all
answer 404, and a plugin that is down answers 502 so the caller retries.

## Health

The panel asks every active plugin how it is doing every five minutes and
puts the answer on its card. Without a check of its own, a plugin that
answers is reported as working.

```php
use AdminBolt\Plugin\Health\Health;

$plugin->health(function () use ($plugin) {
    $token = $plugin->admin()->secrets()->get('provider.api_key');

    if ($token === null) {
        return Health::failing('No API key yet. Add it on the settings page.');
    }

    return Health::ok();
});
```

`Health::ok()`, `Health::degraded($message)` or `Health::failing($message)`.
The message is the plugin's own words to the administrator, at most 500
characters, shown as plain text. A check that throws is reported as failing,
and a plugin that does not answer at all as not answering.

The check has five seconds. Look at what the plugin already knows (a
missing setting, the last sync's result in its store) rather than calling
the provider each time.

The administrators are told when a plugin turns degraded, failing or
unreachable, and once more when it recovers; never on every check. This is
only a report: it never switches a plugin off. The panel does that on its
own only when hook deliveries keep failing.

## Trying them

The [testing kit](testing.md) runs jobs, records events, calls webhooks and
asks for health the way the panel does.
