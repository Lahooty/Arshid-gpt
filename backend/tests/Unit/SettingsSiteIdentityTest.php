<?php

declare(strict_types=1);

namespace Tests\Unit;

use Modules\Settings\Domain\Site\SiteIdentity;
use PHPUnit\Framework\TestCase;

final class SettingsSiteIdentityTest extends TestCase
{
    public function test_identity_round_trips_as_an_array(): void
    {
        $identity = new SiteIdentity(
            name: 'Arshida',
            title: 'Arshida Business OS',
            tagline: 'Build once. Operate smarter.',
            status: 'maintenance',
        );

        self::assertSame('Arshida', $identity->toArray()['name']);
        self::assertSame('Arshida Business OS', $identity->toArray()['title']);
        self::assertSame('Build once. Operate smarter.', $identity->toArray()['tagline']);
        self::assertSame('maintenance', $identity->toArray()['status']);
    }

    public function test_identity_rejects_an_invalid_status(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SiteIdentity(name: 'Arshida', title: 'Arshida', status: 'offline');
    }
}
