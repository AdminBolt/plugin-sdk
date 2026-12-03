<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Health;

/**
 * How the plugin is doing, in its own words (AB-1639).
 *
 *     $plugin->health(function () use ($plugin) {
 *         if ($plugin->setting('api_key') === null) {
 *             return Health::failing('No API key is set.');
 *         }
 *
 *         return Health::ok();
 *     });
 *
 * The panel asks every few minutes and shows the answer on the plugin's
 * card; when it turns to degraded or failing, every administrator is told
 * once, and again when it recovers. Keep the check cheap: it runs on a timer,
 * not when somebody asks. A plugin that does not answer is shown as not
 * responding, whatever it last said.
 */
final class Health implements \JsonSerializable
{
    public const OK = 'ok';
    public const DEGRADED = 'degraded';
    public const FAILING = 'failing';

    private function __construct(
        public readonly string $status,
        public readonly ?string $message,
    ) {
    }

    public static function ok(?string $message = null): self
    {
        return new self(self::OK, $message);
    }

    /** Working, but not fully: a provider slow to answer, a quota nearly used. */
    public static function degraded(string $message): self
    {
        return new self(self::DEGRADED, $message);
    }

    /** Not doing what it is for: no credentials, a provider refusing every call. */
    public static function failing(string $message): self
    {
        return new self(self::FAILING, $message);
    }

    /** @return array{status: string, message: ?string} */
    public function jsonSerialize(): array
    {
        return ['status' => $this->status, 'message' => $this->message === null ? null : mb_substr($this->message, 0, 500)];
    }
}
