<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Api;

use AdminBolt\Plugin\Api\Resource\Databases;
use AdminBolt\Plugin\Api\Resource\DatabaseUsers;
use AdminBolt\Plugin\Api\Resource\DnsRecords;
use AdminBolt\Plugin\Api\Resource\Domains;
use AdminBolt\Plugin\Api\Resource\EmailAccounts;
use AdminBolt\Plugin\Api\Resource\FtpAccounts;
use AdminBolt\Plugin\Api\Resource\HostingAccounts;
use AdminBolt\Plugin\Api\Resource\HostingPlans;
use AdminBolt\Plugin\Api\Resource\IpBlockers;
use AdminBolt\Plugin\Api\Resource\Resellers;
use AdminBolt\Plugin\Api\Resource\Services;
use AdminBolt\Plugin\Api\Resource\SslCertificates;

/**
 * The panel's admin REST API, server-wide and unscoped.
 *
 * Reaching it at all requires the plugin's key to have been minted with
 * owner_type "admin", which the panel only does for a plugin whose manifest
 * declares admin scopes and whose install an administrator approved. A plugin
 * that only needs to act on one account should use {@see ClientApi} instead:
 * a narrower key is a smaller blast radius when the plugin has a bug.
 */
final class AdminApi
{
    public function __construct(private readonly ApiClient $client)
    {
    }

    public function hostingAccounts(): HostingAccounts
    {
        return new HostingAccounts($this->client);
    }

    public function hostingPlans(): HostingPlans
    {
        return new HostingPlans($this->client);
    }

    public function resellers(): Resellers
    {
        return new Resellers($this->client);
    }

    public function domains(): Domains
    {
        return new Domains($this->client, 'hosting-account/domains');
    }

    public function dnsRecords(): DnsRecords
    {
        return new DnsRecords($this->client, 'hosting-account/dns-records');
    }

    public function emailAccounts(): EmailAccounts
    {
        return new EmailAccounts($this->client, 'hosting-account/email-accounts');
    }

    public function databases(): Databases
    {
        return new Databases($this->client, 'hosting-account/databases');
    }

    public function databaseUsers(): DatabaseUsers
    {
        return new DatabaseUsers($this->client, 'hosting-account/database-users');
    }

    public function ftpAccounts(): FtpAccounts
    {
        return new FtpAccounts($this->client, 'hosting-account/ftp-accounts');
    }

    public function ipBlockers(): IpBlockers
    {
        return new IpBlockers($this->client, 'hosting-account/ip-blockers');
    }

    public function sslCertificates(): SslCertificates
    {
        return new SslCertificates($this->client, 'hosting-account/ssl-certificates');
    }

    public function services(): Services
    {
        return new Services($this->client);
    }

    /** @return array<mixed> */
    public function statistics(): array
    {
        return $this->client->get('admin/statistics');
    }

    /** @return array<mixed> */
    public function health(): array
    {
        return $this->client->get('health');
    }

    /**
     * Put a notification in every administrator's bell. The panel shows it under the
     * plugin's name, as plain text, with one button that opens the plugin's
     * own admin page. Scope admin:plugin-notifications:write; up to 30 an hour.
     *
     * @param string $level info, success, warning or danger
     * @throws \AdminBolt\Plugin\Exception\ApiException 429 over the hourly limit
     */
    public function notify(string $title, ?string $body = null, string $level = 'info'): void
    {
        $this->client->post('plugin-notifications', array_filter([
            'title' => $title,
            'body' => $body,
            'level' => $level,
        ], static fn ($value): bool => $value !== null));
    }

    /** The plugin's own server-wide passwords and tokens (scope admin:plugin-secrets:write), kept encrypted by the panel. */
    public function secrets(): Secrets
    {
        return new Secrets($this->client);
    }

    /** Work for later, server-wide (scope admin:plugin-jobs:write). See {@see Jobs}. */
    public function jobs(): Jobs
    {
        return new Jobs($this->client);
    }

    /**
     * Tell the plugins listening for it that something happened, as
     * "<this plugin's id>:<event>" (scope admin:plugin-events:write). The
     * event must be one the manifest declares under "events"; the panel
     * delivers it to every active plugin that subscribed, through its queue.
     *
     * @param array<string, mixed> $data at most 64 KB as JSON
     */
    public function emit(string $event, array $data = []): void
    {
        $this->client->post('plugin-events', ['event' => $event, 'data' => $data === [] ? new \stdClass() : $data]);
    }

    /**
     * Anything without a typed resource yet: system updates, runtimes,
     * migrations. The client signs and retries the call the same way.
     */
    public function raw(): ApiClient
    {
        return $this->client;
    }
}
