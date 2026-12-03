<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Api;

/**
 * Work for later, run by the panel's queue (AB-1639).
 *
 *     $plugin->admin()->jobs()->dispatch('rebuild-index');
 *     $plugin->clientFor($hook)->jobs()->dispatch('import', ['file' => $path], delay: 60);
 *
 * The panel keeps the job, hands it to the plugin's handler for that name
 * (Plugin::job()) once the delay is up, and retries it on the panel's backoff
 * when the handler fails, so a plugin needs no queue, worker or cron of its
 * own. A job queued through an account's client API runs for that account:
 * clientFor() in the handler acts on it.
 *
 * Scopes admin:plugin-jobs:write and client:plugin-jobs:write. The job name
 * must be one the manifest declares under "jobs".
 */
final class Jobs
{
    public function __construct(private readonly ApiClient $client)
    {
    }

    /**
     * @param array<string, mixed> $data what the handler receives; at most 64 KB as JSON
     * @param int $delay seconds before it runs, up to a day
     * @return string the job's id, as the panel's deliveries page shows it
     */
    public function dispatch(string $job, array $data = [], int $delay = 0): string
    {
        $answer = $this->client->post('plugin-jobs', [
            'job' => $job,
            'data' => $data === [] ? new \stdClass() : $data,
            'delay' => max(0, $delay),
        ]);

        return (string) ($answer['data']['id'] ?? '');
    }
}
