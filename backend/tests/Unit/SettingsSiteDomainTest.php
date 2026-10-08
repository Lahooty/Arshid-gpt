<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use Modules\Settings\Domain\Site\SiteDomain;
use PHPUnit\Framework\TestCase;

final class SettingsSiteDomainTest extends TestCase
{
    public function test_domain_round_trips_to_array(): void
    {
        $domain = new SiteDomain(
            hostname: 'Example.com',
            verificationMethod: 'dns',
            verificationToken: 'token',
        );

        self::assertSame('example.com', $domain->toArray()['hostname']);
        self::assertSame('dns', $domain->toArray()['verification_method']);
    }

    public function test_domain_rejects_paths(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SiteDomain('example.com/path');
    }
}
