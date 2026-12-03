<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Webhook;

use AdminBolt\Plugin\Exception\PluginException;
use AdminBolt\Plugin\Support\Json;

/**
 * A call from outside the panel to one of the plugin's webhooks: a payment
 * provider confirming a charge, a DNS host reporting a change.
 *
 * It arrived at the panel's public address, and the panel passed it on
 * inside a signed request, so the plugin never listens on the network. That
 * signature says the panel forwarded it, nothing more: anyone on the
 * internet can call a webhook URL. Check the caller's own proof before acting
 * on it, with verifyHmac() or the provider's library.
 */
final class WebhookRequest
{
    /**
     * @param array<string, string> $headers lower-case names
     * @param array<string, mixed> $query
     */
    private function __construct(
        public readonly string $name,
        public readonly string $method,
        public readonly array $headers,
        public readonly array $query,
        private readonly string $body,
        public readonly string $ip,
        public readonly string $receivedAt,
    ) {
    }

    /** @param array<mixed> $envelope */
    public static function fromArray(array $envelope): self
    {
        $name = $envelope['webhook'] ?? null;

        if (!is_string($name) || $name === '') {
            throw new PluginException('Webhook envelope has no "webhook".');
        }

        $body = (string) ($envelope['body'] ?? '');

        if (($envelope['body_encoding'] ?? null) === 'base64') {
            $decoded = base64_decode($body, true);
            $body = $decoded === false ? '' : $decoded;
        }

        $headers = [];

        foreach ((array) ($envelope['headers'] ?? []) as $key => $value) {
            $headers[strtolower((string) $key)] = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }

        return new self(
            name: $name,
            method: strtoupper((string) ($envelope['method'] ?? 'POST')),
            headers: $headers,
            query: is_array($envelope['query'] ?? null) ? $envelope['query'] : [],
            body: $body,
            ip: (string) ($envelope['ip'] ?? ''),
            receivedAt: (string) ($envelope['received_at'] ?? ''),
        );
    }

    public static function fromJson(string $json): self
    {
        return self::fromArray(Json::decode($json, 'webhook envelope'));
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** The body exactly as the caller sent it, which is what a signature covers. */
    public function body(): string
    {
        return $this->body;
    }

    /** @return array<mixed> the body decoded as JSON, or an empty array */
    public function json(): array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Whether a header carries the HMAC of the body under a shared secret,
     * the way most providers sign their calls. The header may carry the hex
     * digest alone or after a prefix such as "sha256=".
     */
    public function verifyHmac(string $secret, string $header, string $algorithm = 'sha256', string $prefix = ''): bool
    {
        $given = $this->header($header);

        if ($given === null || $secret === '') {
            return false;
        }

        if ($prefix !== '' && str_starts_with($given, $prefix)) {
            $given = substr($given, strlen($prefix));
        }

        return hash_equals(hash_hmac($algorithm, $this->body, $secret), trim($given));
    }
}
