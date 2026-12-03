<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Api\Resource;

/**
 * Database users and their grants.
 */
final class DatabaseUsers extends Resource
{
    public function __construct(
        \AdminBolt\Plugin\Api\ApiClient $client,
        private readonly string $basePath = 'database-users',
    ) {
        parent::__construct($client);
    }

    protected function path(): string
    {
        return $this->basePath;
    }

    /**
     * Grant a user a database. Without privileges the panel grants SELECT,
     * INSERT, UPDATE and DELETE; an application that creates its own tables
     * (WordPress does) names the rest, as the list the panel validates:
     * ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'DROP', ...].
     *
     * A comma-separated string is accepted and sent as that list, for code
     * written against the old signature, which the panel always refused.
     *
     * @param list<string>|string|null $privileges
     * @return array<mixed>
     */
    public function assignDatabase(int|string $userId, int|string $databaseId, array|string|null $privileges = null): array
    {
        $body = ['database_id' => $databaseId];

        if (is_string($privileges)) {
            $privileges = array_values(array_filter(array_map('trim', explode(',', $privileges)), static fn (string $item): bool => $item !== ''));
        }

        if ($privileges !== null) {
            $body['privileges'] = array_values($privileges);
        }

        return $this->client->post($this->path() . '/' . rawurlencode((string) $userId) . '/assign-database', $body);
    }

    /**
     * Revokes the grant without dropping the user.
     *
     * @return array<mixed>
     */
    public function unassignDatabase(int|string $userId, int|string $databaseId): array
    {
        return $this->client->delete(sprintf(
            '%s/%s/databases/%s',
            $this->path(),
            rawurlencode((string) $userId),
            rawurlencode((string) $databaseId)
        ));
    }

    /** @return array<mixed> */
    public function changePassword(int|string $userId, string $password): array
    {
        return $this->client->post($this->path() . '/' . rawurlencode((string) $userId) . '/change-password', [
            'password' => $password,
        ]);
    }
}
