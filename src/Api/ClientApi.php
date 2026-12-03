<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Api;

use AdminBolt\Plugin\Api\Resource\Account;
use AdminBolt\Plugin\Api\Resource\Cli;
use AdminBolt\Plugin\Api\Resource\CronJobs;
use AdminBolt\Plugin\Api\Resource\Databases;
use AdminBolt\Plugin\Api\Resource\DatabaseUsers;
use AdminBolt\Plugin\Api\Resource\DnsRecords;
use AdminBolt\Plugin\Api\Resource\Domains;
use AdminBolt\Plugin\Api\Resource\EmailAccounts;
use AdminBolt\Plugin\Api\Resource\Files;
use AdminBolt\Plugin\Api\Resource\FtpAccounts;
use AdminBolt\Plugin\Api\Resource\IpBlockers;
use AdminBolt\Plugin\Api\Resource\Services;
use AdminBolt\Plugin\Api\Resource\SslCertificates;
use AdminBolt\Plugin\Api\Resource\Wordpress;

/**
 * The panel's client REST API, scoped to exactly one hosting account.
 *
 * Which account depends on the key. A hosting-account key always acts on its
 * own; an admin or reseller key acts on whichever account
 * {@see ClientApi::forAccount()} names, and a reseller key only on accounts it
 * owns. Every query the panel runs is scoped to that account, so a path
 * traversal or an id from another account comes back 404, not someone else's
 * data.
 */
final class ClientApi
{
    public function __construct(
        private readonly ApiClient $client,
        public readonly ?string $hostingAccount = null,
    ) {
    }

    /**
     * Act on a specific account, by username.
     *
     * Only meaningful for an admin or reseller key: the panel ignores the
     * header for a hosting-account key, which can only ever act on itself.
     *
     * A plugin's key is neither. It may not choose an account at all: the
     * panel decides which one and says so in the grant it puts in the page
     * envelope, and without that grant the call is refused. So a plugin
     * should reach the client API through
     * {@see \AdminBolt\Plugin\Plugin::clientFor()}, which passes it.
     */
    public function forAccount(string $username, ?string $grant = null): self
    {
        $headers = ['X-Hosting-Account' => $username];

        if ($grant !== null && $grant !== '') {
            $headers['X-Plugin-Account-Grant'] = $grant;
        }

        return new self($this->client->withHeaders($headers), $username);
    }

    public function account(): Account
    {
        return new Account($this->client);
    }

    public function domains(): Domains
    {
        return new Domains($this->client);
    }

    public function dnsRecords(): DnsRecords
    {
        return new DnsRecords($this->client);
    }

    public function emailAccounts(): EmailAccounts
    {
        return new EmailAccounts($this->client);
    }

    public function databases(): Databases
    {
        return new Databases($this->client);
    }

    public function databaseUsers(): DatabaseUsers
    {
        return new DatabaseUsers($this->client);
    }

    public function ftpAccounts(): FtpAccounts
    {
        return new FtpAccounts($this->client);
    }

    public function cronJobs(): CronJobs
    {
        return new CronJobs($this->client);
    }

    public function ipBlockers(): IpBlockers
    {
        return new IpBlockers($this->client);
    }

    public function sslCertificates(): SslCertificates
    {
        return new SslCertificates($this->client);
    }

    public function files(): Files
    {
        return new Files($this->client);
    }

    /**
     * Running the commands this plugin declared in its manifest.
     *
     * Only a plugin reaches this, and only for the commands an administrator
     * approved. See Cli for why it is shaped that way.
     */
    public function cli(): Cli
    {
        return new Cli($this->client);
    }

    public function wordpress(): Wordpress
    {
        return new Wordpress($this->client);
    }

    public function services(): Services
    {
        return new Services($this->client);
    }

    /** @return array<mixed> */
    public function errorLogs(array $query = []): array
    {
        return $this->client->get('error-logs', $query);
    }

    /**
     * Put a notification in the account's customer's bell. The panel shows it under the
     * plugin's name, as plain text, with one button that opens the plugin's
     * own client page. Scope client:plugin-notifications:write; up to 30 an hour for each account, and refused for an account whose plan does not give the plugin.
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

    /** Work for later, for this account (scope client:plugin-jobs:write). See {@see Jobs}. */
    public function jobs(): Jobs
    {
        return new Jobs($this->client);
    }

    /** The plugin's passwords and tokens for this account (scope client:plugin-secrets:write), kept encrypted by the panel. */
    public function secrets(): Secrets
    {
        return new Secrets($this->client);
    }

    /**
     * Anything without a typed resource yet: applications, PostgreSQL remote
     * access, SSO token minting.
     */
    public function raw(): ApiClient
    {
        return $this->client;
    }
}
