# Calling the panel API

The panel exposes two REST APIs and the SDK wraps both.

**Admin** is server-wide: accounts, plans, resellers, every account's
resources. **Client** is scoped to exactly one hosting account, and the panel
scopes every query it runs to that account.

```php
$plugin->admin()->hostingAccounts()->all();
$plugin->client('acme')->domains()->all();
```

Prefer the client API. A narrower key is a smaller blast radius when the
plugin has a bug, and most plugins only ever act on the account whose
operation triggered the hook:

```php
$plugin->on(Hook::DOMAIN_CREATED, function (HookRequest $hook) use ($plugin) {
    $plugin->clientFor($hook)->dnsRecords()->createRecord(
        domainId: $hook->payload('id'),
        type: 'TXT',
        name: '_acme-verify',
        content: 'provisioned-by-my-plugin',
    );
});
```

## Authentication and scopes

The panel mints an API key when the plugin is installed and writes it into
`runtime.json`. The SDK sends it as `X-API-Key` and `X-API-Secret` on every
request. The key is restricted to the endpoints the manifest declared:

```json
"api": { "scopes": ["client:domains:read", "client:dns-records:write"] }
```

A call outside those scopes comes back 403. Declare the narrowest set that
works: the scopes are shown to the administrator approving the install, and
"this plugin can read and write everything" is a reason to say no.

Acting on another account with an admin or reseller key sends
`X-Hosting-Account`. A reseller key may only name accounts it owns; a
hosting-account key ignores the header entirely and always acts on itself.

### Plan features

Many client endpoints sit behind a feature of the customer's hosting plan:
DNS records behind the Zone Editor, for example. A plugin's key is not held
to those. In an account whose plan gives the plugin (its own `plugin:<id>`
feature, and not switched off by the customer) it reaches every endpoint its
scopes allow, so a DNS plugin works for a customer whose plan leaves the Zone
Editor out. In an account whose plan does not give the plugin, the endpoint
answers 403 as it would to the customer.

## Accounts nobody is looking at

`clientFor()` acts on the account a page or a hook is about, and the panel's
envelope is what vouches for it. Background work has no envelope: a
`schedule.minute` handler moving jobs along, a nightly scan of every account.
For that, ask the panel for a grant:

```json
"api": { "scopes": ["admin:hosting-accounts:read", "admin:account-grants:write", "client:cli:execute"] },
"hooks": ["schedule.minute"]
```

```php
$plugin->on(Hook::SCHEDULE_MINUTE, function () use ($plugin) {
    foreach ($plugin->admin()->hostingAccounts()->all() as $account) {
        $plugin->clientForAccount($account['username'])->cli()->jobs();
    }
});
```

The grant is short-lived and the SDK reuses it until it is close to expiring.
The panel refuses an account that does not exist and one whose owner has
switched the plugin off for it, and audits every grant it hands out.
`admin:account-grants:write` is shown to the administrator as access to every
account on the server, because that is what it is: ask for it only when the
plugin has background work to do.

## Notifications

A plugin that gave up on something, or finished something somebody waits
for, says so in the panel's bell rather than on a page of its own nobody
opens:

```json
"api": { "scopes": ["admin:plugin-notifications:write", "client:plugin-notifications:write"] }
```

```php
$plugin->admin()->notify('Sync failed', 'example.com was refused by the provider.', 'danger');
$plugin->clientFor($request)->notify('Your report is ready');
```

The administrators' bell, or the bell of the account's customer. The panel
puts the plugin's name in front of the title, shows both as plain text, and
adds one button that opens the plugin's own page in that panel; there is no
way to link anywhere else. Levels are `info`, `success`, `warning` and
`danger`. Up to 30 an hour for each audience; past that the call answers 429.
A customer's bell is refused for an account whose plan does not give the
plugin. Both scopes are shown to the administrator as low risk.

## Secrets

Passwords and API tokens a plugin needs, its own or a customer's, are kept
by the panel, encrypted with the panel's own key, so a plugin never invents
its own encryption or keeps a key file of its own:

```json
"api": { "scopes": ["admin:plugin-secrets:write", "client:plugin-secrets:write"] }
```

```php
$plugin->admin()->secrets()->put('provider.api_key', $key);        // the plugin's own
$token = $plugin->clientFor($request)->secrets()->get('api_token'); // this account's, or null
```

`names()` lists a set without the values and `delete()` forgets one. A plugin
sees only its own secrets, and an account's only through that account. They
go with the plugin's data: when it is removed without keeping its data, or
its kept data is deleted later, and an account's go with the account. Names
are 1 to 64 letters, digits, dots, dashes and underscores; a value is at most
8 KB, up to 200 in one set. A setting of type `secret` in the manifest is
still the place for what the administrator types in.

## Jobs and events

Background jobs (`admin:plugin-jobs:write`, `client:plugin-jobs:write`) and
events for other plugins (`admin:plugin-events:write`) are described in
[jobs, events, webhooks and health](runtime.md). All three scopes are shown to
the administrator as low risk.

## Errors

A non-2xx answer throws `ApiException`, carrying the panel's own message:

```php
try {
    $plugin->client('acme')->domains()->create(['domain' => 'example.com']);
} catch (ApiException $e) {
    if ($e->isAuthorizationFailure()) {
        // The key is wrong, inactive, IP-blocked, or not scoped to this endpoint.
        // Retrying will never help.
    }

    $e->validationErrors(); // ['domain' => ['The domain field is required.']]
}
```

`TransportException` is different: no answer arrived at all. The panel may
still have done the work.

## Retries

Reads are retried on 429 and 5xx with exponential backoff and jitter,
honouring `Retry-After`.

Writes are **not** replayed after a transport failure. A timeout on a domain
creation is ambiguous, the panel may well have created it, and a replay would
create a second one. The exception reaches the caller instead. A 429 is the
exception to the exception: it is refused before the panel does any work, so
replaying it repeats nothing.

## What is wrapped

Typed resources cover accounts, plans, resellers, domains, DNS records, email
accounts, databases and their users, FTP accounts, cron jobs, IP blockers, TLS
certificates, the file manager, WordPress and services.

Everything else is one call away, signed and retried identically:

```php
$plugin->admin()->raw()->get('system-updates');
$plugin->client('acme')->raw()->post('applications/12/restart');
```

Endpoints the panel does not implement say so instead of failing at runtime.
`$api->databases()->update(...)` throws immediately with the reason: a
database has no editable fields, so there is no update endpoint.

## Running commands

Separate from the REST resources, and shaped differently on purpose:

```php
$plugin->clientFor($request)->cli()->run('artisan', ['command' => 'migrate'], cwd: 'shop');
```

A plugin names a command it declared in its manifest and an administrator
approved; the panel builds the command line. [commands.md](commands.md) is the
whole of it.

## Calling something that is not the panel

An integration plugin has a second half: the service it exists to connect the
panel to, with that service's own address and its own authentication. The SDK
signs nothing for that half, but it does hand over the transport:

```php
$response = $plugin->http()->send('GET', $base . '/api/health', [
    'Authorization' => 'Bearer ' . $plugin->setting('token'),
]);

$health = $response->json();
```

It is the same client the panel calls go through, which is the point: a test
that hands `Plugin::create()` a `FakeHttpClient` sees these calls too, so the
third-party half of a plugin is testable without the third party.

`http(timeout: 60, verifyTls: false)` is for the one case that differs from the
default, a service on the same box behind a certificate nothing in the trust
store signed. Both arguments are ignored when a client was injected, so asking
for them in production code does not defeat a fake in a test.

## Hooks fire on your own calls

Creating a domain through the API fires `domain.creating` and
`domain.created` like any other creation, including for the plugin that
made the call. A plugin that creates a domain from inside its own
`domain.created` handler will recurse. Guard with the delivery id or a
marker of your own.
