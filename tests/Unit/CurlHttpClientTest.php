<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Exception\TransportException;
use AdminBolt\Plugin\Http\CurlHttpClient;
use AdminBolt\Plugin\Tests\TestCase;

final class CurlHttpClientTest extends TestCase
{
    /**
     * A plugin that fetches a URL a customer typed must not read the
     * server's own files or talk raw TCP to its services.
     */
    public function test_only_http_and_https_are_fetched(): void
    {
        foreach (['file:///etc/passwd', 'gopher://127.0.0.1:6379/_INFO', 'dict://127.0.0.1:11211/stats', 'ftp://127.0.0.1/', '/etc/passwd'] as $url) {
            try {
                (new CurlHttpClient(timeout: 2, connectTimeout: 1))->send('GET', $url);
                self::fail('Fetched ' . $url);
            } catch (TransportException $e) {
                self::assertStringContainsString('Only http and https', $e->getMessage(), $url);
            }
        }
    }
}
