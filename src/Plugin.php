<?php

declare(strict_types=1);

namespace AdminBolt\Plugin;

use AdminBolt\Plugin\Api\AdminApi;
use AdminBolt\Plugin\Api\ApiClient;
use AdminBolt\Plugin\Api\ClientApi;
use AdminBolt\Plugin\Hook\Dispatcher;
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Hook\HookHandler;
use AdminBolt\Plugin\Hook\HookRequest;
use AdminBolt\Plugin\Hook\HookResponse;
use AdminBolt\Plugin\Http\CurlHttpClient;
use AdminBolt\Plugin\Health\Health;
use AdminBolt\Plugin\Http\HttpClient;
use AdminBolt\Plugin\Jobs\Job;
use AdminBolt\Plugin\Logging\FileLogger;
use AdminBolt\Plugin\Logging\Logger;
use AdminBolt\Plugin\Logging\NullLogger;
use AdminBolt\Plugin\Runtime\CliRuntime;
use AdminBolt\Plugin\Runtime\HttpRuntime;
use AdminBolt\Plugin\Storage\Store;
use AdminBolt\Plugin\Support\Translator;
use AdminBolt\Plugin\Ui\Page;
use AdminBolt\Plugin\Ui\UiRequest;
use AdminBolt\Plugin\Ui\UiResponse;
use AdminBolt\Plugin\Ui\UiRouter;
use AdminBolt\Plugin\Webhook\WebhookRequest;
use AdminBolt\Plugin\Webhook\WebhookResponse;

/**
 * A plugin.
 *
 * This is the whole surface most plugins need:
 *
 *     $plugin = Plugin::boot(__DIR__);
 *
 *     $plugin->on(Hook::DOMAIN_CREATING, function (HookRequest $hook) use ($plugin) {
 *         $domain = (string) $hook->payload('domain');
 *
 *         if (str_ends_with($domain, '.test')) {
 *             return HookResponse::reject('.test domains cannot be hosted here.');
 *         }
 *
 *         return HookResponse::ok();
 *     });
 *
 *     $plugin->run();
 *
 * Nothing here touches the panel's codebase. A plugin is an ordinary PHP
 * application that happens to speak two contracts: the signed hook envelope
 * and the panel's REST API. It can be written with any framework or none, it
 * ships and versions on its own, and the panel neither loads its classes nor
 * shares a process with it.
 */
final class Plugin
{
    private ?AdminApi $admin = null;

    private ?ClientApi $client = null;

    /**
     * Grants this process has already been given, by account username, so a
     * tick that touches one account fifty times asks the panel once.
     *
     * @var array<string, array{grant: string, expires: int}>
     */
    private array $grants = [];

    /**
     * Built on first use, and only when nothing was injected. A plugin that
     * never calls out keeps a curl handle it does not need out of memory.
     */
    private ?HttpClient $defaultHttp = null;

    private readonly UiRouter $ui;

    private ?Translator $translator = null;

    /** @var array<string, callable(Job): mixed> */
    private array $jobs = [];

    /** @var array<string, \Closure(WebhookRequest): WebhookResponse> */
    private array $webhooks = [];

    /** @var (\Closure(): Health)|null */
    private ?\Closure $health = null;

    public function __construct(
        private readonly Manifest $manifest,
        private readonly Config $config,
        private readonly Dispatcher $dispatcher,
        private readonly Logger $logger,
        private readonly ?HttpClient $http = null,
        ?UiRouter $ui = null,
    ) {
        $this->ui = $ui ?? new UiRouter($logger);
    }

    /**
     * The normal entry point: find plugin.json, load the configuration the
     * panel wrote, and start logging where the panel expects to find it.
     *
     * @param string|null $directory where to start looking for plugin.json.
     *        Defaults to the directory of the file that called this, so an
     *        entrypoint in public/ finds a manifest in the plugin root.
     */
    public static function boot(?string $directory = null, ?Logger $logger = null, ?HttpClient $http = null): self
    {
        $directory ??= self::callerDirectory();

        $manifest = Manifest::discover($directory);
        $config = Config::load();
        $logger ??= self::defaultLogger($config);

        return new self($manifest, $config, new Dispatcher($logger), $logger, $http, new UiRouter($logger));
    }

    /**
     * Explicit construction, for tests and for a plugin that gets its
     * configuration from somewhere other than the panel's runtime file.
     */
    public static function create(Manifest $manifest, Config $config, ?Logger $logger = null, ?HttpClient $http = null): self
    {
        $logger ??= new NullLogger();

        return new self($manifest, $config, new Dispatcher($logger), $logger, $http, new UiRouter($logger));
    }

    /**
     * Subscribe to a hook.
     *
     * The handler receives a {@see HookRequest} and returns a
     * {@see HookResponse}. Returning nothing is the same as returning ok(),
     * which is what a notification handler usually wants.
     *
     * @param callable(HookRequest): (HookResponse|null) $handler
     */
    public function on(string $hook, callable $handler): self
    {
        $this->dispatcher->on($hook, static function (HookRequest $request) use ($handler): HookResponse {
            $result = $handler($request);

            return $result instanceof HookResponse ? $result : HookResponse::ok();
        });

        return $this;
    }

    public function register(HookHandler $handler): self
    {
        $this->dispatcher->register($handler);

        return $this;
    }

    /**
     * Add a page to the panel.
     *
     * The slug must also appear under "ui" in plugin.json, which is what puts
     * it in the navigation and decides which panel it belongs to. This
     * handler supplies what is on it.
     *
     *     $plugin->page('overview', fn (UiRequest $request) => Page::make('Cloudflare')
     *         ->stats(Stat::make('Zones', $this->zoneCount($request)))
     *         ->add(Table::make()->columns(...)->rows(...)));
     *
     * The handler describes the page; the panel renders it with its own
     * components. Nothing here emits HTML.
     *
     * @param callable(UiRequest): Page $handler
     */
    public function page(string $slug, callable $handler): self
    {
        $this->ui->page($slug, $handler);

        return $this;
    }

    /**
     * Draw something in one of the panel's own positions.
     *
     * A page is somewhere a customer goes. A slot is something they meet
     * without going anywhere: a line in the footer, a note under the
     * navigation, a card above the content of every page.
     *
     *     $plugin->slot('footer-note', fn (UiRequest $request) => Page::make('')
     *         ->add(Text::make('Backups ran an hour ago')));
     *
     * The slug must also appear under "slots" in plugin.json, which is what
     * decides the position and the panel it is drawn in. What comes back is a
     * page description and the panel renders it with its own components,
     * exactly as it renders a page, so there is no markup here either.
     *
     * Two things are worth knowing about where this runs. It is rendered
     * while somebody is waiting for a page that has nothing to do with this
     * plugin, so it has a short timeout and the panel holds on to the answer
     * for as long as the manifest asks. And there is no Livewire component
     * behind a render hook, so anything with a button on it is dropped: a
     * slot that needs one links to a page instead.
     *
     * @param callable(UiRequest): Page $handler
     */
    public function slot(string $slug, callable $handler): self
    {
        // The same registration a page gets, because the panel asks for a
        // slot exactly as it asks for a page. The separate name is for the
        // reader: a plugin's slots and its pages are different things to
        // think about even where the mechanism is one.
        $this->ui->page($slug, $handler);

        return $this;
    }

    /**
     * Handle a button press or a form submission from one of the pages.
     *
     * Only registered names are reachable, and the panel will not invoke one
     * that is not on the page it rendered.
     *
     * @param callable(UiRequest): UiResponse $handler
     */
    public function action(string $name, callable $handler): self
    {
        $this->ui->action($name, $handler);

        return $this;
    }

    /**
     * Serve a built front end for a page, instead of describing one.
     *
     * For the rare page the panel's components cannot express: output that
     * streams while something runs, a canvas, an editor. The manifest entry
     * for the page has to declare "render": "iframe", and the two have to
     * agree or the panel asks for a description this plugin will not send.
     *
     *     $plugin->app('console', __DIR__ . '/../ui/dist');
     *
     * What is given up is everything the declarative path does for free: the
     * operator's theme, dark mode, the phone layout, translation, and having
     * no markup to escape.
     */
    public function app(string $slug, string $directory): self
    {
        $this->ui->app($slug, $directory);

        return $this;
    }

    /**
     * Handle a background job the plugin queues for itself with
     * jobs()->dispatch() (AB-1639). The name must be declared in the
     * manifest under "jobs".
     *
     * The handler has the job timeout of the panel to finish, two minutes
     * unless the operator changed it, rather than a hook's few seconds.
     * Returning finishes the job; throwing or returning HookResponse::error()
     * has the panel run it again on its backoff, up to its attempts, after
     * which it is parked on the panel's deliveries page.
     *
     * @param callable(Job): mixed $handler
     */
    public function job(string $name, callable $handler): self
    {
        if ($this->jobs === []) {
            $this->dispatcher->on(Hook::PLUGIN_JOB, function (HookRequest $request): HookResponse {
                $job = Job::fromRequest($request);
                $handler = $this->jobs[$job->name] ?? null;

                if ($handler === null) {
                    // Not retried into oblivion: a job nothing handles fails
                    // once and is parked with this reason.
                    return HookResponse::error(sprintf('This plugin has no handler for the job "%s".', $job->name));
                }

                $result = $handler($job);

                return $result instanceof HookResponse ? $result : HookResponse::ok();
            });
        }

        $this->jobs[$name] = $handler;

        return $this;
    }

    /**
     * Tell other plugins something happened (AB-1639): they receive it as
     * the hook "<this plugin's id>:<event>" if they subscribed to it. The
     * event must be declared in the manifest under "events". Shorthand for
     * admin()->emit().
     *
     * @param array<string, mixed> $data
     */
    public function emit(string $event, array $data = []): void
    {
        $this->admin()->emit($event, $data);
    }

    /**
     * Answer calls from outside the panel at webhookUrl($name) (AB-1639).
     * The name must be declared in the manifest under "webhooks".
     *
     * The panel receives the call on its public address and hands it over,
     * signed, so the plugin keeps listening only to the panel. Anyone can
     * call the URL: check the caller's own signature before acting.
     *
     * @param callable(WebhookRequest): (WebhookResponse|null) $handler
     */
    public function webhook(string $name, callable $handler): self
    {
        $this->webhooks[$name] = static function (WebhookRequest $request) use ($handler): WebhookResponse {
            $result = $handler($request);

            return $result instanceof WebhookResponse ? $result : WebhookResponse::ok();
        };

        return $this;
    }

    /**
     * Where the outside world calls one of this plugin's webhooks: the
     * address to give a payment provider or a DNS host.
     */
    public function webhookUrl(string $name): string
    {
        return $this->config->panelUrl . '/plugin-webhooks/' . rawurlencode($this->manifest->id) . '/' . rawurlencode($name);
    }

    /**
     * How the plugin is doing, for its card in the panel (AB-1639). The panel
     * asks every few minutes; see {@see Health}.
     *
     * @param callable(): Health $check
     */
    public function health(callable $check): self
    {
        $this->health = \Closure::fromCallable($check);

        return $this;
    }

    public function ui(): UiRouter
    {
        return $this->ui;
    }

    /**
     * Runs after every delivery, for logging and metrics. Cannot change the
     * outcome.
     *
     * @param callable(HookRequest, HookResponse): void $observer
     */
    public function observe(callable $observer): self
    {
        $this->dispatcher->observe($observer);

        return $this;
    }

    /**
     * Serve deliveries, using whichever transport the manifest declares.
     * The last line of a plugin's entrypoint.
     */
    public function run(): void
    {
        $this->warnAboutGaps();

        if ($this->manifest->transport() === 'cli') {
            (new CliRuntime($this->config, $this->dispatcher, $this->logger))->run();
        }

        $this->httpRuntime()->run();
    }

    public function httpRuntime(): HttpRuntime
    {
        return new HttpRuntime($this->config, $this->manifest, $this->dispatcher, $this->logger, $this->ui, $this->webhooks, $this->health);
    }

    /**
     * The transport for whatever this plugin talks to that is not the panel.
     *
     * The panel's own APIs are reached through admin() and client(), which
     * sign every call and retry the ones worth retrying. An integration
     * plugin has a second half the SDK knows nothing about: the service it
     * exists to connect the panel to, with that service's own authentication.
     *
     *     $grafana = $plugin->http()->send('GET', $base . '/api/health', [
     *         'Authorization' => 'Bearer ' . $plugin->setting('token'),
     *     ]);
     *
     * It is the same client the panel calls go through, so a test that hands
     * Plugin::create() a fake sees these calls too. Without it a plugin has
     * to build its own curl handle, and the third-party half of it -- usually
     * the half most worth testing -- stops being reachable from a test.
     *
     * The arguments are for the one case that differs from the default: a
     * service on the same box behind a certificate nothing in the trust store
     * signed, or a call slow enough to need its own ceiling. They are ignored
     * when a client was injected, so passing them does not defeat a fake.
     */
    public function http(?int $timeout = null, ?bool $verifyTls = null): HttpClient
    {
        if ($this->http !== null) {
            return $this->http;
        }

        if ($timeout === null && $verifyTls === null) {
            return $this->defaultHttp ??= new CurlHttpClient(timeout: $this->config->timeout);
        }

        return new CurlHttpClient(
            timeout: $timeout ?? $this->config->timeout,
            verifyTls: $verifyTls ?? true,
        );
    }

    /**
     * The panel's admin API, server-wide.
     */
    public function admin(): AdminApi
    {
        return $this->admin ??= new AdminApi(
            ApiClient::fromConfig($this->config, '', $this->http, $this->logger)
        );
    }

    /**
     * The panel's client API.
     *
     * With a username, acts on that account, which requires an admin or
     * reseller key. Without one, acts on whatever account the key belongs to.
     */
    public function client(?string $hostingAccount = null, ?string $grant = null): ClientApi
    {
        $api = $this->client ??= new ClientApi(
            ApiClient::fromConfig($this->config, '/client', $this->http, $this->logger)
        );

        return $hostingAccount === null ? $api : $api->forAccount($hostingAccount, $grant);
    }

    /**
     * The client API scoped to the account a request concerns.
     *
     * Takes a hook delivery or a page request, because both carry the account
     * in the panel's signed envelope and both want the same thing: act on
     * that account and no other. This is the safe default, and the reason a
     * plugin should almost never name an account itself.
     */
    public function clientFor(HookRequest|UiRequest|Job $request): ClientApi
    {
        if ($request instanceof Job) {
            $request = $request->request;
        }

        $username = $request->hostingAccountUsername();

        if ($username === null) {
            return $this->client();
        }

        // The grant travels with the account, because it is the panel's word
        // for that account and the client API will not act on a plugin key
        // without it. A request that carries no grant is one the panel did
        // not scope to an account, and the call is refused rather than
        // quietly reaching further than was approved.
        return $this->client($username, $request->hostingAccountGrant());
    }

    /**
     * The client API for an account nobody is looking at.
     *
     * clientFor() is the account a page or a hook is about, vouched for by
     * the panel's envelope. Background work has no envelope: a schedule hook
     * moving queued jobs along, a nightly scan of every account. This asks
     * the panel for a short-lived grant for the named account instead, which
     * needs the "admin:account-grants:write" scope an administrator approved.
     *
     * The panel refuses an account that does not exist, and one whose owner
     * switched this plugin off for it. Every grant is audited.
     */
    public function clientForAccount(string $username): ClientApi
    {
        $held = $this->grants[$username] ?? null;

        // Thirty seconds of margin, so a grant cannot expire between being
        // handed out here and arriving at the panel.
        if ($held === null || $held['expires'] <= time() + 30) {
            $answer = $this->admin()->raw()->post('account-grants', ['account' => $username]);

            $expires = strtotime((string) ($answer['expires_at'] ?? ''));

            $held = [
                'grant' => (string) ($answer['grant'] ?? ''),
                'expires' => $expires === false ? time() : $expires,
            ];

            $this->grants[$username] = $held;
        }

        return $this->client($username, $held['grant']);
    }

    /**
     * Where this plugin keeps what it knows about one account.
     *
     * Settings are the operator's and apply to the whole plugin; this is the
     * other kind of state, the kind a page accumulates for the customer
     * looking at it. Pass the request and it is scoped to that account; pass
     * nothing and it is the plugin's own.
     */
    public function store(HookRequest|UiRequest|Job|null $request = null): Store
    {
        if ($request instanceof Job) {
            $request = $request->request;
        }

        $account = match (true) {
            $request instanceof UiRequest => $request->hostingAccountUsername(),
            $request instanceof HookRequest => $request->hostingAccountUsername(),
            default => null,
        };

        return Store::forAccount($this->config->path('data'), $account);
    }

    /**
     * The same per-account store, for an account named outright.
     *
     * For background work, which has no request to take the account from:
     * a schedule hook scanning every account keeps what it found for each
     * one exactly where that account's page will look for it.
     */
    public function storeForAccount(string $username): Store
    {
        return Store::forAccount($this->config->path('data'), $username);
    }

    public function config(): Config
    {
        return $this->config;
    }

    /**
     * The plugin's own lang/<locale>.json files, for text a plugin writes
     * outside a page, such as a veto message. On a page, $request->t() is
     * the same thing in the viewer's language.
     */
    public function translator(): Translator
    {
        return $this->translator ??= Translator::forManifest($this->manifest);
    }

    public function manifest(): Manifest
    {
        return $this->manifest;
    }

    public function logger(): Logger
    {
        return $this->logger;
    }

    public function dispatcher(): Dispatcher
    {
        return $this->dispatcher;
    }

    /**
     * A setting the operator filled in, as declared in plugin.json.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->config->setting($key, $default);
    }

    /**
     * Mismatches between what the manifest promises and what the plugin
     * actually registered.
     *
     * Every one of these is silent at runtime: the panel keeps delivering a
     * hook nothing handles, or puts a page in the menu that opens onto an
     * error. Logged at startup rather than thrown, since a half-finished
     * plugin should still boot.
     */
    private function warnAboutGaps(): void
    {
        $unhandled = array_diff($this->manifest->hookNames(), $this->dispatcher->registeredHooks());

        if ($unhandled !== []) {
            $this->logger->warning('Manifest subscribes to hooks with no handler registered', [
                'hooks' => array_values($unhandled),
            ]);
        }

        // A job is delivered to the plugin that queued it, never declared
        // under "hooks".
        $undeclared = array_diff($this->dispatcher->registeredHooks(), $this->manifest->hookNames(), [Hook::PLUGIN_JOB]);

        if ($undeclared !== []) {
            // The panel only delivers what the manifest declared, so these
            // handlers will never run.
            $this->logger->warning('Handlers registered for hooks the manifest does not declare; the panel will not deliver them', [
                'hooks' => array_values($undeclared),
            ]);
        }

        foreach (['jobs' => [$this->manifest->jobs(), array_keys($this->jobs)], 'webhooks' => [$this->manifest->webhooks(), array_keys($this->webhooks)]] as $kind => [$declared, $handled]) {
            if (($missing = array_diff($declared, $handled)) !== []) {
                $this->logger->warning(sprintf('Manifest declares %s with no handler registered', $kind), [$kind => array_values($missing)]);
            }

            if (($extra = array_diff($handled, $declared)) !== []) {
                // The panel refuses to queue or forward what the manifest
                // does not name, so these never run.
                $this->logger->warning(sprintf('Handlers registered for %s the manifest does not declare; the panel will not run them', $kind), [$kind => array_values($extra)]);
            }
        }

        // A page in the navigation with nothing behind it is a menu entry
        // that opens onto an error, which is worse than no menu entry.
        $declaredPages = array_filter(
            $this->manifest->ui(),
            static fn (array $page): bool => $page['render'] !== 'iframe'
        );
        $missingPages = array_diff(
            array_map(static fn (array $page): string => $page['slug'], $declaredPages),
            $this->ui->pageSlugs()
        );

        if ($missingPages !== []) {
            $this->logger->warning('Manifest declares panel pages with no handler registered', [
                'pages' => array_values($missingPages),
            ]);
        }

        // A slot registers as a page does, so the manifest's slots count too.
        $undeclaredPages = array_diff(
            $this->ui->pageSlugs(),
            $this->manifest->pageSlugs(),
            $this->manifest->slotSlugs()
        );

        if ($undeclaredPages !== []) {
            // Nothing links to them, so nobody will ever open them.
            $this->logger->warning('Pages registered that the manifest does not declare; they will not appear in the panel', [
                'pages' => array_values($undeclaredPages),
            ]);
        }
    }

    private static function defaultLogger(Config $config): Logger
    {
        $directory = $config->paths['logs'] ?? null;

        if ($directory === null) {
            return new NullLogger();
        }

        return new FileLogger(
            rtrim($directory, '/') . '/' . $config->pluginId . '.log',
            (string) $config->setting('log_level', 'info'),
        );
    }

    private static function callerDirectory(): string
    {
        $frame = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? null;
        $file = $frame['file'] ?? null;

        return is_string($file) ? dirname($file) : (getcwd() ?: '.');
    }
}
