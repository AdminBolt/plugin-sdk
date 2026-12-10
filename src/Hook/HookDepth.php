<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Hook;

/**
 * How many hook deliveries deep the current call is, so plugins that react
 * to each other's writes cannot loop.
 *
 * The panel stamps every delivery with a depth (the envelope's "depth", also
 * sent as the X-Bolt-Hook-Depth header): 1 for something a person, a
 * schedule or a queued job started. While a handler runs, every panel API
 * call this SDK makes sends that depth back, and whatever the call sets going
 * is delivered one level deeper. Past level 3 the panel neither asks
 * blocking hooks nor queues notifications.
 *
 * Nothing to do in a plugin: the dispatcher sets it and the API client sends
 * it. A plugin that calls the panel with its own HTTP client while handling a
 * hook should send the header itself.
 */
final class HookDepth
{
    public const HEADER = 'X-Bolt-Hook-Depth';

    private static ?int $current = null;

    /** The depth of the delivery being handled, null outside a delivery. */
    public static function current(): ?int
    {
        return self::$current;
    }

    /**
     * Runs $work with $depth in force and puts the previous value back
     * afterwards, also when $work throws.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function during(int $depth, callable $work): mixed
    {
        $previous = self::$current;
        self::$current = max(1, $depth);

        try {
            return $work();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * The header for a panel API call: empty outside a delivery.
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        return self::$current === null ? [] : [self::HEADER => (string) self::$current];
    }
}
