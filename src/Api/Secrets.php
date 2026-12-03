<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Api;

use AdminBolt\Plugin\Exception\ApiException;

/**
 * The plugin's own passwords and tokens, kept encrypted by the panel.
 *
 * Through AdminApi it is the plugin's server-wide set (scope
 * admin:plugin-secrets:write), through ClientApi one account's set (scope
 * client:plugin-secrets:write), for example a customer's API token. A
 * plugin only ever sees its own. They go with the plugin's data: when it is
 * removed without keeping it, or its kept data is deleted later.
 *
 * Names are 1 to 64 letters, digits, dots, dashes and underscores; a value
 * is at most 8 KB, and a plugin keeps up to 200 in one set.
 */
final class Secrets
{
    public function __construct(private readonly ApiClient $client)
    {
    }

    /** The value, or null when there is no such secret. */
    public function get(string $name): ?string
    {
        try {
            $answer = $this->client->get('plugin-secrets/' . rawurlencode($name));
        } catch (ApiException $e) {
            if ($e->status === 404) {
                return null;
            }

            throw $e;
        }

        $value = $answer['data']['value'] ?? null;

        return is_string($value) ? $value : null;
    }

    public function put(string $name, string $value): void
    {
        $this->client->put('plugin-secrets/' . rawurlencode($name), ['value' => $value]);
    }

    public function delete(string $name): void
    {
        $this->client->delete('plugin-secrets/' . rawurlencode($name));
    }

    /**
     * The names in the set, never the values.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $answer = $this->client->get('plugin-secrets');

        return array_values(array_filter((array) ($answer['data'] ?? []), 'is_string'));
    }
}
