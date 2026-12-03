<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Api\AdminApi;
use AdminBolt\Plugin\Api\ApiClient;
use AdminBolt\Plugin\Api\ClientApi;
use AdminBolt\Plugin\Testing\FakeHttpClient;
use AdminBolt\Plugin\Tests\TestCase;

/**
 * The bell and the encrypted secrets the panel keeps for a plugin, on both
 * APIs.
 */
final class NotificationsAndSecretsTest extends TestCase
{
    private function api(FakeHttpClient $http): ApiClient
    {
        return new ApiClient('https://panel.test:2087/api', 'key-1', 'secret-1', $http);
    }

    public function test_a_notification_to_the_administrators(): void
    {
        $http = (new FakeHttpClient())->queueJson(201, ['message' => 'Sent.']);

        (new AdminApi($this->api($http)))->notify('Sync failed', 'example.com was refused.', 'danger');

        $sent = $http->lastRequest();
        self::assertSame('POST', $sent['method']);
        self::assertSame('https://panel.test:2087/api/plugin-notifications', $sent['url']);
        self::assertSame(['title' => 'Sync failed', 'body' => 'example.com was refused.', 'level' => 'danger'], json_decode((string) $sent['body'], true));
    }

    public function test_a_notification_to_the_accounts_customer_leaves_out_an_empty_body(): void
    {
        $http = (new FakeHttpClient())->queueJson(201, ['message' => 'Sent.']);

        (new ClientApi($this->api($http)->withPrefix('/client')))->notify('Your report is ready');

        $sent = $http->lastRequest();
        self::assertSame('https://panel.test:2087/api/client/plugin-notifications', $sent['url']);
        self::assertSame(['title' => 'Your report is ready', 'level' => 'info'], json_decode((string) $sent['body'], true));
    }

    public function test_a_secret_is_kept_read_and_forgotten(): void
    {
        $http = (new FakeHttpClient())
            ->queueJson(200, ['message' => 'Kept.'])
            ->queueJson(200, ['data' => ['name' => 'api.token', 'value' => 's3cret']])
            ->queueJson(200, ['data' => ['api.token']])
            ->queueJson(200, ['message' => 'Gone.']);
        $secrets = (new ClientApi($this->api($http)->withPrefix('/client')))->secrets();

        $secrets->put('api.token', 's3cret');
        self::assertSame('PUT', $http->lastRequest()['method']);
        self::assertSame('https://panel.test:2087/api/client/plugin-secrets/api.token', $http->lastRequest()['url']);

        self::assertSame('s3cret', $secrets->get('api.token'));
        self::assertSame(['api.token'], $secrets->names());

        $secrets->delete('api.token');
        self::assertSame('DELETE', $http->lastRequest()['method']);
    }

    public function test_a_missing_secret_reads_as_null(): void
    {
        $http = (new FakeHttpClient())->queueJson(404, ['message' => 'There is no such secret.']);

        self::assertNull((new AdminApi($this->api($http)))->secrets()->get('nothing'));
    }
}
