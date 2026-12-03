<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Testing;

use AdminBolt\Plugin\Config;
use AdminBolt\Plugin\Exception\TransportException;
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Hook\Signature;
use AdminBolt\Plugin\Http\HttpClient;
use AdminBolt\Plugin\Http\HttpResponse;
use AdminBolt\Plugin\Manifest;
use AdminBolt\Plugin\Plugin;
use AdminBolt\Plugin\Runtime\RuntimeResult;

/**
 * The panel, as a plugin's own tests need it: something to drive the plugin
 * with, and something that answers the plugin's calls.
 *
 *     $panel = FakePanel::for(__DIR__ . '/../plugin.json', settings: ['api_key' => 'k']);
 *     MyPlugin::register($panel->plugin());
 *
 *     $panel->on('GET', '/client/domains', ['data' => [['id' => 1, 'domain' => 'example.com']]]);
 *
 *     $answer = $panel->hook(Hook::DOMAIN_CREATED, ['id' => 1, 'domain' => 'example.com'], account: 'acme');
 *     $page = $panel->page('settings', account: 'acme');
 *     $result = $panel->action('settings', 'save', input: ['token' => 'x'], account: 'acme');
 *
 * Every delivery goes through the plugin's real runtime: signed with the
 * hook secret, verified, routed and answered, exactly as the panel's would
 * be. Every call the plugin makes, to the panel or to anything else, comes
 * back here; the panel's own plugin endpoints (secrets, notifications,
 * account grants, background jobs, events) answer by themselves, and the rest
 * answer what a test stubs with on(). A call nothing answers is a failure
 * that names the call, rather than an empty 200 the plugin misreads.
 *
 * The plugin gets a data directory of its own, removed again by cleanup()
 * or when this object goes away.
 */
final class FakePanel implements HttpClient
{
    public const URL = 'https://panel.test';

    public const HOOK_SECRET = 'fake-panel-hook-secret';

    private ?Plugin $plugin = null;

    private readonly Config $config;

    private readonly string $directory;

    /** @var list<array{method: string, pattern: string, answer: mixed, status: int}> */
    private array $routes = [];

    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    private array $sent = [];

    /** @var array<string, array<string, string>> secrets by account, '' for the plugin's own */
    private array $secrets = [];

    /** @var list<array{account: ?string, title: string, body: ?string, level: string}> */
    private array $notifications = [];

    /** @var list<array{account: ?string, name: string, data: array<string, mixed>, delay: int}> */
    private array $jobs = [];

    /** @var list<array{event: string, data: array<string, mixed>}> */
    private array $events = [];

    /** @var array<string, int> account ids by username, handed out in order */
    private array $accounts = [];

    private int $deliveries = 0;

    /**
     * @param array<string, mixed> $settings what the operator filled in, as plugin.json declares it
     */
    private function __construct(private readonly Manifest $manifest, array $settings, string $panelVersion)
    {
        $this->directory = sys_get_temp_dir() . '/bolt-fake-panel-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/data', 0o755, true);
        mkdir($this->directory . '/logs', 0o755, true);

        $this->config = Config::fromArray([
            'panel' => ['url' => self::URL, 'version' => $panelVersion],
            'plugin' => ['id' => $manifest->id, 'install_id' => 'inst_test'],
            'api' => ['key' => 'test-key', 'secret' => 'test-secret'],
            'hooks' => ['secret' => self::HOOK_SECRET],
            'settings' => $settings,
            'paths' => ['data' => $this->directory . '/data', 'logs' => $this->directory . '/logs'],
        ], 'FakePanel');
    }

    /**
     * @param string|Manifest $manifest the plugin's plugin.json, or a manifest already read
     * @param array<string, mixed> $settings
     */
    public static function for(string|Manifest $manifest, array $settings = [], string $panelVersion = '1.9.9'): self
    {
        return new self(is_string($manifest) ? Manifest::fromFile($manifest) : $manifest, $settings, $panelVersion);
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * The plugin under test, built once. Register its handlers on it the way
     * its entrypoint does, then drive it with hook(), page() and action().
     */
    public function plugin(): Plugin
    {
        return $this->plugin ??= Plugin::create($this->manifest, $this->config, http: $this);
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function dataDirectory(): string
    {
        return $this->directory . '/data';
    }

    /** Removes the plugin's data directory. Safe to call more than once. */
    public function cleanup(): void
    {
        if (is_dir($this->directory)) {
            self::remove($this->directory);
        }
    }

    // ------------------------------------------------------------------
    // What the panel and the rest of the world answer.
    // ------------------------------------------------------------------

    /**
     * Answer a call the plugin makes.
     *
     * The URL is a path under the panel's API ("/client/domains",
     * "/hosting-accounts"), or a whole URL for anything else
     * ("https://api.vendor.test/v1/zones"). "*" matches anything within one
     * path segment and "**" anything at all; the query string is ignored.
     *
     * The answer is an array (sent as JSON), a string (sent as it is), an
     * HttpResponse, a TransportException (nothing answered), or a callable
     * given the request that returns any of those. The newest matching stub
     * wins, so a test can override one set up in setUp().
     *
     * @param mixed $answer
     */
    public function on(string $method, string $url, mixed $answer, int $status = 200): self
    {
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => str_starts_with($url, '/') ? self::URL . '/api' . $url : $url,
            'answer' => $answer,
            'status' => $status,
        ];

        return $this;
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse
    {
        $method = strtoupper($method);
        $request = compact('method', 'url', 'headers', 'body');
        $this->sent[] = $request;

        foreach (array_reverse($this->routes) as $route) {
            if (($route['method'] === $method || $route['method'] === '*') && self::matches($route['pattern'], $url)) {
                return $this->answer($route['answer'], $route['status'], $request);
            }
        }

        $own = $this->panelEndpoint($method, $url, $headers, $body);

        if ($own !== null) {
            return $own;
        }

        throw new \LogicException(sprintf(
            'Nothing answers %s %s. Stub it with $panel->on(%s, %s, ...).',
            $method,
            $url,
            var_export($method, true),
            var_export(str_starts_with($url, self::URL . '/api') ? substr((string) parse_url($url, PHP_URL_PATH), 4) : $url, true),
        ));
    }

    // ------------------------------------------------------------------
    // Driving the plugin, through its real runtime.
    // ------------------------------------------------------------------

    /**
     * Deliver a hook, as the panel's queue would.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $actor who did it; a customer of the account by default
     */
    public function hook(string $hook, array $payload = [], ?string $account = null, array $actor = [], int $attempt = 1): HookResult
    {
        $context = $account === null ? new \stdClass() : ['hosting_account' => $this->account($account)];

        $result = $this->deliver('/', [
            'hook' => $hook,
            'delivery_id' => sprintf('dlv_test_%04d', ++$this->deliveries),
            'blocking' => Hook::isBlockable($hook),
            'attempt' => $attempt,
            'occurred_at' => gmdate('c'),
            'panel' => ['version' => (string) $this->config->panelVersion, 'url' => self::URL],
            'actor' => $actor !== [] ? $actor : ($account !== null ? ['type' => 'client', 'username' => $account] : ['type' => 'system']),
            'context' => $context,
            'payload' => $payload === [] ? new \stdClass() : $payload,
        ], [Signature::HEADER_HOOK => $hook]);

        return HookResult::from($result);
    }

    /**
     * Draw a page, as the panel does when somebody opens it.
     *
     * @param array<string, mixed> $params query parameters, such as ['page' => 2]
     */
    public function page(string $slug, ?string $account = null, string $panel = 'client', array $params = [], string $locale = 'en'): PageResult
    {
        $result = $this->deliver('/ui/' . rawurlencode($slug), $this->uiEnvelope($slug, $account, $panel, $params, $locale));

        return PageResult::from($result);
    }

    /**
     * Press a button or submit a form on a page.
     *
     * @param array<string, mixed> $input the form's or the modal's values
     * @param array<string, mixed> $arguments what the button carried, such as a row key
     */
    public function action(
        string $slug,
        string $action,
        array $input = [],
        array $arguments = [],
        ?string $account = null,
        string $panel = 'client',
        string $locale = 'en',
    ): ActionResult {
        $envelope = $this->uiEnvelope($slug, $account, $panel, [], $locale);
        $envelope['action'] = $action;
        $envelope['input'] = $input === [] ? new \stdClass() : $input;
        $envelope['arguments'] = $arguments === [] ? new \stdClass() : $arguments;

        $result = $this->deliver('/ui/' . rawurlencode($slug) . '/' . rawurlencode($action), $envelope);

        return ActionResult::from($result);
    }

    /**
     * Call one of the plugin's webhooks from outside, as a provider would;
     * the panel forwards it the way it forwards a real one.
     *
     * @param array<string, string> $headers the caller's own, such as its signature
     * @param array<string, mixed> $query
     */
    public function webhook(string $name, string $body = '', array $headers = [], string $method = 'POST', array $query = [], string $ip = '203.0.113.10'): WebhookResult
    {
        $binary = $body !== '' && !mb_check_encoding($body, 'UTF-8');

        $result = $this->deliver('/webhook/' . rawurlencode($name), [
            'webhook' => $name,
            'method' => strtoupper($method),
            'headers' => array_change_key_case($headers) === [] ? new \stdClass() : array_change_key_case($headers),
            'query' => $query === [] ? new \stdClass() : $query,
            'body' => $binary ? base64_encode($body) : $body,
            'body_encoding' => $binary ? 'base64' : 'utf8',
            'ip' => $ip,
            'received_at' => gmdate('c'),
        ]);

        return WebhookResult::from($result);
    }

    /**
     * Ask the plugin how it is doing, as the panel's health check does.
     *
     * @return array{status: string, message: ?string}|null null when the plugin has no check of its own
     */
    public function health(): ?array
    {
        $result = $this->plugin()->httpRuntime()->handle('GET', '/health', $this->sign(''), '');
        $decoded = json_decode($result->body, true);

        return is_array($decoded['health'] ?? null) ? $decoded['health'] : null;
    }

    /**
     * Post a raw, already signed request to the plugin's runtime. For a test
     * of what the plugin does with a delivery the helpers above would not
     * produce: a stale timestamp, a body the panel would never send.
     *
     * @param array<string, string> $headers
     */
    public function post(string $path, string $body, array $headers = []): RuntimeResult
    {
        return $this->plugin()->httpRuntime()->handle('POST', $path, $headers, $body);
    }

    /**
     * The headers the panel signs a body with.
     *
     * @return array<string, string>
     */
    public function sign(string $body, ?int $timestamp = null): array
    {
        $timestamp ??= time();

        return [
            Signature::HEADER_SIGNATURE => Signature::compute(self::HOOK_SECRET, $timestamp, $body),
            Signature::HEADER_TIMESTAMP => (string) $timestamp,
            Signature::HEADER_PLUGIN => $this->manifest->id,
            Signature::HEADER_CONTRACT => '1',
            'Content-Type' => 'application/json',
        ];
    }

    // ------------------------------------------------------------------
    // What the plugin did.
    // ------------------------------------------------------------------

    /**
     * The calls the plugin made, oldest first, optionally only those of one
     * method to URLs matching a pattern (as on()).
     *
     * @return list<array{method: string, url: string, headers: array<string, string>, body: ?string, json: mixed}>
     */
    public function requests(?string $method = null, ?string $url = null): array
    {
        $pattern = $url === null ? null : (str_starts_with($url, '/') ? self::URL . '/api' . $url : $url);
        $found = [];

        foreach ($this->sent as $request) {
            if ($method !== null && strtoupper($method) !== $request['method']) {
                continue;
            }

            if ($pattern !== null && !self::matches($pattern, $request['url'])) {
                continue;
            }

            $request['json'] = $request['body'] === null ? null : json_decode($request['body'], true);
            $found[] = $request;
        }

        return $found;
    }

    /**
     * The bell notifications the plugin sent: account null for the
     * administrators', a username for that account's customer.
     *
     * @return list<array{account: ?string, title: string, body: ?string, level: string}>
     */
    public function notifications(): array
    {
        return $this->notifications;
    }

    /**
     * The secrets the panel holds for the plugin: its own, or one account's.
     *
     * @return array<string, string>
     */
    public function secrets(?string $account = null): array
    {
        return $this->secrets[$account ?? ''] ?? [];
    }

    /**
     * Seed a secret, as if the plugin had kept it earlier.
     */
    public function putSecret(string $name, string $value, ?string $account = null): self
    {
        $this->secrets[$account ?? ''][$name] = $value;

        return $this;
    }

    /**
     * Background jobs the plugin queued and the panel has not run yet.
     *
     * @return list<array{account: ?string, name: string, data: array<string, mixed>, delay: int}>
     */
    public function jobs(): array
    {
        return $this->jobs;
    }

    /**
     * Runs every queued job, oldest first, as the panel's worker would,
     * including jobs the jobs queue while running. A job that fails stays
     * out of the queue; its result says why.
     *
     * @return list<HookResult> one per job run
     */
    public function runJobs(int $limit = 100): array
    {
        $results = [];

        while ($this->jobs !== [] && count($results) < $limit) {
            $job = array_shift($this->jobs);

            $results[] = $this->hook(Hook::PLUGIN_JOB, ['job' => $job['name'], 'data' => $job['data']], $job['account']);
        }

        return $results;
    }

    /**
     * Events the plugin emitted for other plugins.
     *
     * @return list<array{event: string, data: array<string, mixed>}>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * The id the panel uses for an account, stable for the life of this
     * object.
     *
     * @return array{id: int, username: string, grant: string}
     */
    public function account(string $username): array
    {
        $this->accounts[$username] ??= count($this->accounts) + 1;

        return ['id' => $this->accounts[$username], 'username' => $username, 'grant' => 'grant-' . $username];
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $envelope
     * @param array<string, string> $headers
     * @return array{status: int, body: array<string, mixed>}
     */
    private function deliver(string $path, array $envelope, array $headers = []): array
    {
        $body = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $result = $this->post($path, $body, [...$this->sign($body), ...$headers]);
        $decoded = json_decode($result->body, true);

        return ['status' => $result->status, 'body' => is_array($decoded) ? $decoded : []];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function uiEnvelope(string $slug, ?string $account, string $panel, array $params, string $locale): array
    {
        return [
            'slug' => $slug,
            'panel' => $panel,
            'viewer' => $account !== null
                ? ['id' => 1, 'name' => $account, 'username' => $account]
                : ['id' => 1, 'name' => 'Administrator', 'username' => 'admin'],
            'hosting_account' => $account !== null ? $this->account($account) : new \stdClass(),
            'params' => $params === [] ? new \stdClass() : $params,
            'input' => new \stdClass(),
            'arguments' => new \stdClass(),
            'locale' => $locale,
        ];
    }

    /**
     * @param array{method: string, url: string, headers: array<string, string>, body: ?string} $request
     */
    private function answer(mixed $answer, int $status, array $request): HttpResponse
    {
        if (is_callable($answer) && !is_string($answer)) {
            $answer = $answer($request + ['json' => $request['body'] === null ? null : json_decode($request['body'], true)]);
        }

        if ($answer instanceof TransportException) {
            throw $answer;
        }

        if ($answer instanceof HttpResponse) {
            return $answer;
        }

        if (is_array($answer)) {
            return new HttpResponse($status, json_encode($answer, JSON_THROW_ON_ERROR), ['content-type' => 'application/json']);
        }

        return new HttpResponse($status, (string) $answer);
    }

    /**
     * The panel's own endpoints for plugins, kept in memory.
     *
     * @param array<string, string> $headers
     */
    private function panelEndpoint(string $method, string $url, array $headers, ?string $body): ?HttpResponse
    {
        $api = self::URL . '/api';

        if (!str_starts_with($url, $api . '/')) {
            return null;
        }

        $path = (string) parse_url(substr($url, strlen($api)), PHP_URL_PATH);
        $client = str_starts_with($path, '/client/');
        $path = $client ? substr($path, strlen('/client')) : $path;
        $account = $client ? self::header($headers, 'X-Hosting-Account') : null;
        $json = $body === null ? [] : (array) json_decode($body, true);

        $ok = static fn (array $data, int $status = 200): HttpResponse => new HttpResponse($status, json_encode($data, JSON_THROW_ON_ERROR), ['content-type' => 'application/json']);

        if ($method === 'POST' && $path === '/account-grants' && !$client) {
            $username = (string) ($json['account'] ?? '');

            return $ok(['grant' => $this->account($username)['grant'], 'expires_at' => gmdate('c', time() + 3600)], 201);
        }

        if ($method === 'POST' && $path === '/plugin-notifications') {
            $this->notifications[] = [
                'account' => $account,
                'title' => (string) ($json['title'] ?? ''),
                'body' => isset($json['body']) ? (string) $json['body'] : null,
                'level' => (string) ($json['level'] ?? 'info'),
            ];

            return $ok(['message' => 'Sent.'], 201);
        }

        if ($method === 'POST' && $path === '/plugin-jobs') {
            // As the panel does: only a job the manifest declares.
            if (!in_array($json['job'] ?? null, $this->manifest->jobs(), true)) {
                return $ok([
                    'message' => 'The given data was invalid.',
                    'errors' => ['job' => ['The plugin\'s manifest does not declare this job under "jobs".']],
                ], 422);
            }

            $this->jobs[] = [
                'account' => $account,
                'name' => (string) ($json['job'] ?? ''),
                'data' => (array) ($json['data'] ?? []),
                'delay' => (int) ($json['delay'] ?? 0),
            ];

            return $ok(['message' => 'Queued.', 'data' => ['id' => 'job_test_' . count($this->jobs)]], 201);
        }

        if ($method === 'POST' && $path === '/plugin-events' && !$client) {
            if (!in_array($json['event'] ?? null, $this->manifest->events(), true)) {
                return $ok([
                    'message' => 'The given data was invalid.',
                    'errors' => ['event' => ['The plugin\'s manifest does not declare this event under "events".']],
                ], 422);
            }

            $this->events[] = ['event' => (string) ($json['event'] ?? ''), 'data' => (array) ($json['data'] ?? [])];

            return $ok(['message' => 'Sent.'], 202);
        }

        if (str_starts_with($path, '/plugin-secrets')) {
            $scope = $account ?? '';
            $name = rawurldecode(ltrim(substr($path, strlen('/plugin-secrets')), '/'));

            return match (true) {
                $method === 'GET' && $name === '' => $ok(['data' => array_keys($this->secrets[$scope] ?? [])]),
                $method === 'GET' => isset($this->secrets[$scope][$name])
                    ? $ok(['data' => ['name' => $name, 'value' => $this->secrets[$scope][$name]]])
                    : $ok(['message' => 'There is no such secret.'], 404),
                $method === 'PUT' => (function () use ($scope, $name, $json, $ok): HttpResponse {
                    $this->secrets[$scope][$name] = (string) ($json['value'] ?? '');

                    return $ok(['message' => 'Kept.']);
                })(),
                $method === 'DELETE' => (function () use ($scope, $name, $ok): HttpResponse {
                    unset($this->secrets[$scope][$name]);

                    return $ok(['message' => 'Gone.']);
                })(),
                default => null,
            };
        }

        return null;
    }

    /** @param array<string, string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private static function matches(string $pattern, string $url): bool
    {
        $url = explode('?', $url, 2)[0];
        $regex = '#^' . str_replace(['\*\*', '\*'], ['.*', '[^/]*'], preg_quote($pattern, '#')) . '$#';

        return preg_match($regex, $url) === 1;
    }

    private static function remove(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;
            is_dir($full) && !is_link($full) ? self::remove($full) : @unlink($full);
        }

        @rmdir($path);
    }
}
