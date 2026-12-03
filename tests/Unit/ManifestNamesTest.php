<?php

declare(strict_types=1);

namespace AdminBolt\Plugin\Tests\Unit;

use AdminBolt\Plugin\Exception\ManifestException;
use AdminBolt\Plugin\Hook\Hook;
use AdminBolt\Plugin\Tests\TestCase;

/**
 * The jobs, events and webhooks a manifest declares, and another plugin's
 * event as a hook.
 */
final class ManifestNamesTest extends TestCase
{
    public function test_jobs_events_and_webhooks_are_read(): void
    {
        $manifest = $this->manifest(['jobs' => ['import', 'rebuild-index'], 'events' => ['zone.imported'], 'webhooks' => ['stripe']]);

        self::assertSame(['import', 'rebuild-index'], $manifest->jobs());
        self::assertSame(['zone.imported'], $manifest->events());
        self::assertSame(['stripe'], $manifest->webhooks());
    }

    public function test_a_name_that_cannot_be_in_a_url_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('webhooks[0] must be 1 to 64 lower-case letters');

        $this->manifest(['webhooks' => ['Stripe Events']]);
    }

    public function test_a_name_declared_twice_is_refused(): void
    {
        $this->expectException(ManifestException::class);
        $this->expectExceptionMessage('"jobs" names one of them twice.');

        $this->manifest(['jobs' => ['import', 'import']]);
    }

    public function test_another_plugins_event_may_be_subscribed_to_but_not_blocked_on(): void
    {
        self::assertTrue(Hook::isPluginEvent('acme-backup:backup.finished'));
        self::assertTrue(Hook::isKnown('acme-backup:backup.finished'));
        self::assertFalse(Hook::isPluginEvent('backup.finished'));
        self::assertFalse(Hook::isPluginEvent('Acme:Backup'));

        self::assertContains('acme-backup:backup.finished', $this->manifest(['hooks' => ['acme-backup:backup.finished', 'domain.created']])->hookNames());

        $this->expectException(ManifestException::class);
        $this->manifest(['hooks' => [['event' => 'acme-backup:backup.finished', 'blocking' => true]]]);
    }

    public function test_a_job_is_the_plugins_own_and_never_a_notification(): void
    {
        self::assertTrue(Hook::isLifecycle(Hook::PLUGIN_JOB));
        self::assertNotContains(Hook::PLUGIN_JOB, Hook::notifications());
    }
}
