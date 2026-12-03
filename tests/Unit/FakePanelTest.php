<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Exception\ApiException;
use AdminBolt\Plugin\Health\Health;
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Hook\HookRequest;
use AdminBolt\Plugin\Hook\HookResponse;
use AdminBolt\Plugin\Jobs\Job;
use AdminBolt\Plugin\Testing\FakePanel;
use AdminBolt\Plugin\Tests\TestCase;
use AdminBolt\Plugin\Ui\Action;
use AdminBolt\Plugin\Ui\Column;
use AdminBolt\Plugin\Ui\Page;
use AdminBolt\Plugin\Ui\Table;
use AdminBolt\Plugin\Ui\UiRequest;
use AdminBolt\Plugin\Ui\UiResponse;
use AdminBolt\Plugin\Webhook\WebhookRequest;
use AdminBolt\Plugin\Webhook\WebhookResponse;

/**
 * The testing kit a plugin's own tests use: a panel that drives the plugin
 * through its real runtime and answers the plugin's calls.
 */
final class FakePanelTest extends TestCase
{
    private function panel(array $manifest = [], array $settings = []): FakePanel
    {
        return FakePanel::for($this->manifest(array_replace([
            'ui' => [['panel' => 'client', 'slug' => 'zones', 'title' => 'Zones']],
            'jobs' => ['import', 'reindex'],
            'events' => ['zone.imported'],
            'webhooks' => ['provider'],
        ], $manifest)), $settings);
    }

    public function test_a_hook_reaches_the_handler_signed_and_for_its_account(): void
    {
        $panel = $this->panel();
        $panel->on('GET', '/client/domains', ['data' => [['id' => 1, 'domain' => 'example.com']]]);

        $panel->plugin()->on(Hook::DOMAIN_CREATED, function (HookRequest $hook) use ($panel) {
            $domains = $panel->plugin()->clientFor($hook)->domains()->all();

            return HookResponse::ok(['count' => count($domains['data'])]);
        });

        $result = $panel->hook(Hook::DOMAIN_CREATED, ['id' => 1, 'domain' => 'example.com'], account: 'acme');

        self::assertTrue($result->ok());
        self::assertSame(1, $result->data['count']);

        $call = $panel->requests('GET', '/client/domains')[0];
        self::assertSame('acme', $call['headers']['X-Hosting-Account']);
        self::assertSame('grant-acme', $call['headers']['X-Plugin-Account-Grant']);
    }

    public function test_a_blocking_hook_can_be_rejected(): void
    {
        $panel = $this->panel();
        $panel->plugin()->on(Hook::DOMAIN_CREATING, fn (HookRequest $hook) => HookResponse::reject('No .test domains.'));

        $result = $panel->hook(Hook::DOMAIN_CREATING, ['domain' => 'x.test'], account: 'acme');

        self::assertTrue($result->rejected());
        self::assertSame('No .test domains.', $result->message);
    }

    public function test_a_page_and_its_action(): void
    {
        $panel = $this->panel();
        $plugin = $panel->plugin();

        $plugin->page('zones', fn (UiRequest $request) => Page::make('Zones for ' . $request->hostingAccountUsername())->add(
            Table::make()->columns(Column::make('zone', 'Zone'))->rows([['zone' => 'example.com']])
                ->rowActions(Action::make('purge', 'Purge')),
        ));
        $plugin->action('purge', fn (UiRequest $request) => $request->input('confirm') === true
            ? UiResponse::notify('Purged ' . $request->argument('zone') . '.')
            : UiResponse::invalid(['confirm' => 'Confirm first.']));

        $page = $panel->page('zones', account: 'acme');

        self::assertTrue($page->ok);
        self::assertSame('Zones for acme', $page->heading());
        self::assertTrue($page->contains('example.com'));
        self::assertSame([['zone' => 'example.com']], $page->rows());
        self::assertContains('purge', $page->actions());

        $done = $panel->action('zones', 'purge', input: ['confirm' => true], arguments: ['zone' => 'example.com'], account: 'acme');
        self::assertSame('Purged example.com.', $done->message());

        $refused = $panel->action('zones', 'purge', account: 'acme');
        self::assertSame(['confirm' => ['Confirm first.']], $refused->errors());
    }

    public function test_a_call_nothing_answers_names_itself(): void
    {
        $panel = $this->panel();
        $panel->plugin()->on(Hook::DOMAIN_CREATED, function () use ($panel) {
            $panel->plugin()->admin()->hostingAccounts()->all();
        });

        $result = $panel->hook(Hook::DOMAIN_CREATED);

        self::assertTrue($result->failed());
        self::assertStringContainsString("Nothing answers GET https://panel.test/api/hosting-accounts", (string) $result->message);
    }

    public function test_the_newest_stub_wins_and_a_callable_sees_the_request(): void
    {
        $panel = $this->panel();
        $panel->on('POST', 'https://api.vendor.test/**', ['ok' => false], 500);
        $panel->on('POST', 'https://api.vendor.test/v1/*', fn (array $request) => ['echo' => $request['json']['zone']]);

        $answer = $panel->plugin()->http()->send('POST', 'https://api.vendor.test/v1/zones?x=1', [], '{"zone":"a.example"}');

        self::assertSame(['echo' => 'a.example'], $answer->json());
    }

    public function test_the_panels_own_endpoints_answer_by_themselves(): void
    {
        $panel = $this->panel();
        $plugin = $panel->plugin();

        $plugin->admin()->secrets()->put('token', 's3cret');
        $plugin->client('acme', 'grant-acme')->secrets()->put('token', 'theirs');
        $plugin->admin()->notify('Sync failed', 'Refused.', 'danger');
        $plugin->client('acme', 'grant-acme')->notify('Ready');

        self::assertSame(['token' => 's3cret'], $panel->secrets());
        self::assertSame(['token' => 'theirs'], $panel->secrets('acme'));
        self::assertSame('s3cret', $plugin->admin()->secrets()->get('token'));
        self::assertNull($plugin->admin()->secrets()->get('missing'));
        self::assertSame([
            ['account' => null, 'title' => 'Sync failed', 'body' => 'Refused.', 'level' => 'danger'],
            ['account' => 'acme', 'title' => 'Ready', 'body' => null, 'level' => 'info'],
        ], $panel->notifications());
    }

    public function test_a_queued_job_runs_for_its_account_and_can_queue_another(): void
    {
        $panel = $this->panel();
        $plugin = $panel->plugin();
        $seen = [];

        $plugin->job('import', function (Job $job) use ($plugin, &$seen) {
            $seen[] = [$job->data('zone'), $job->account(), $job->attempt()];

            if ($job->data('zone') === 'a.example') {
                $plugin->clientFor($job)->jobs()->dispatch('import', ['zone' => 'b.example']);
            }
        });

        $id = $plugin->client('acme', 'grant-acme')->jobs()->dispatch('import', ['zone' => 'a.example'], delay: 30);

        self::assertNotSame('', $id);
        self::assertSame(30, $panel->jobs()[0]['delay']);

        $results = $panel->runJobs();

        self::assertCount(2, $results);
        self::assertSame([['a.example', 'acme', 1], ['b.example', 'acme', 1]], $seen);
        self::assertSame([], $panel->jobs());
    }

    public function test_a_job_nothing_handles_fails_and_says_so(): void
    {
        $panel = $this->panel();
        $panel->plugin()->job('import', fn () => null);
        $panel->plugin()->admin()->jobs()->dispatch('reindex');

        $results = $panel->runJobs();

        self::assertTrue($results[0]->failed());
        self::assertStringContainsString('no handler for the job "reindex"', (string) $results[0]->message);
    }

    public function test_an_undeclared_job_or_event_is_refused_as_the_panel_would(): void
    {
        $panel = $this->panel();

        try {
            $panel->plugin()->admin()->jobs()->dispatch('export');
            self::fail('An undeclared job must be refused.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
        }

        try {
            $panel->plugin()->emit('zone.deleted');
            self::fail('An undeclared event must be refused.');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status);
        }

        self::assertSame([], $panel->jobs());
        self::assertSame([], $panel->events());
    }

    public function test_a_job_that_throws_is_handed_back_for_a_retry(): void
    {
        $panel = $this->panel();
        $panel->plugin()->job('import', fn () => throw new \RuntimeException('Provider down.'));
        $panel->plugin()->admin()->jobs()->dispatch('import');

        self::assertTrue($panel->runJobs()[0]->failed());
    }

    public function test_an_emitted_event_is_recorded(): void
    {
        $panel = $this->panel();

        $panel->plugin()->emit('zone.imported', ['zone' => 'a.example']);

        self::assertSame([['event' => 'zone.imported', 'data' => ['zone' => 'a.example']]], $panel->events());
    }

    public function test_another_plugins_event_is_a_hook_like_any_other(): void
    {
        $panel = $this->panel(['hooks' => ['acme-backup:backup.finished']]);
        $panel->plugin()->on('acme-backup:backup.finished', fn (HookRequest $hook) => HookResponse::ok(['size' => $hook->payload('data.size')]));

        $result = $panel->hook('acme-backup:backup.finished', ['plugin' => 'acme-backup', 'event' => 'backup.finished', 'data' => ['size' => 42]]);

        self::assertSame(42, $result->data['size']);
    }

    public function test_a_webhook_answers_its_caller_and_checks_the_callers_signature(): void
    {
        $panel = $this->panel();
        $panel->plugin()->webhook('provider', function (WebhookRequest $request) {
            if (!$request->verifyHmac('shared', 'X-Signature', prefix: 'sha256=')) {
                return WebhookResponse::refuse();
            }

            return WebhookResponse::json(['received' => $request->json()['event'] ?? null]);
        });

        $body = '{"event":"charge.paid"}';
        $good = $panel->webhook('provider', $body, ['X-Signature' => 'sha256=' . hash_hmac('sha256', $body, 'shared')]);
        $bad = $panel->webhook('provider', $body, ['X-Signature' => 'sha256=nope']);

        self::assertSame(200, $good->status);
        self::assertSame(['received' => 'charge.paid'], $good->json());
        self::assertSame(403, $bad->status);
        self::assertSame(404, $panel->webhook('unknown')->status);
    }

    public function test_a_binary_webhook_body_arrives_as_sent(): void
    {
        $panel = $this->panel();
        $panel->plugin()->webhook('provider', fn (WebhookRequest $request) => WebhookResponse::text(bin2hex($request->body())));

        self::assertSame('00ff10', $panel->webhook('provider', "\x00\xff\x10")->body);
    }

    public function test_the_health_check_is_reported_and_a_throwing_one_is_failing(): void
    {
        $panel = $this->panel();
        self::assertNull($panel->health());

        $panel->plugin()->health(fn () => Health::degraded('Slow provider.'));
        self::assertSame(['status' => 'degraded', 'message' => 'Slow provider.'], $panel->health());

        $panel->plugin()->health(fn () => throw new \RuntimeException('boom'));
        self::assertSame('failing', $panel->health()['status']);
    }

    public function test_the_data_directory_is_the_plugins_and_goes_away(): void
    {
        $panel = $this->panel();
        $directory = $panel->dataDirectory();

        $panel->plugin()->storeForAccount('acme')->put('seen', true);
        self::assertDirectoryExists($directory);

        $panel->cleanup();
        self::assertDirectoryDoesNotExist($directory);
    }

    public function test_a_failed_panel_call_reaches_the_plugin_as_the_panels_error(): void
    {
        $panel = $this->panel();
        $panel->on('GET', '/client/domains', ['message' => 'Forbidden.'], 403);

        $this->expectException(ApiException::class);

        $panel->plugin()->client('acme', 'grant-acme')->domains()->all();
    }
}
