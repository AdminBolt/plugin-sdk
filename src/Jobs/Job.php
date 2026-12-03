<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Jobs;

use AdminBolt\Plugin\Hook\HookRequest;
use AdminBolt\Plugin\Support\Arr;

/**
 * One background job, as its handler receives it.
 *
 *     $plugin->job('import', function (Job $job) use ($plugin) {
 *         $plugin->clientFor($job)->domains()->create(['domain' => $job->data('domain')]);
 *     });
 *
 * Returning normally finishes it. Throwing, or returning HookResponse::error(),
 * hands it back to the panel, which runs it again on its backoff; attempt says
 * which run this is, and the delivery id stays the same across them, so a job
 * that did its work but failed to say so can tell.
 */
final class Job
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public readonly string $name,
        public readonly array $data,
        public readonly HookRequest $request,
    ) {
    }

    public static function fromRequest(HookRequest $request): self
    {
        $data = $request->payload('data', []);

        return new self((string) $request->payload('job', ''), is_array($data) ? $data : [], $request);
    }

    /** Dot notation: data('domain'), data('options.force', false). */
    public function data(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->data, $key, $default);
    }

    /** Which run this is: 1 the first time, more on a retry. */
    public function attempt(): int
    {
        return $this->request->attempt;
    }

    /** The same across retries of this job. */
    public function id(): string
    {
        return $this->request->deliveryId;
    }

    /** The account it was queued for, or null for one queued server-wide. */
    public function account(): ?string
    {
        return $this->request->hostingAccountUsername();
    }
}
