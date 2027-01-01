<?php

declare(strict_types=1);

namespace Tests\Unit\Asset;

use Modules\Asset\Domain\Media\EffectiveAltTextPolicy;
use PHPUnit\Framework\TestCase;

final class EffectiveAltTextPolicyTest extends TestCase
{
    public function test_explicit_override_takes_precedence_and_is_trimmed(): void
    {
        $policy = new EffectiveAltTextPolicy;

        self::assertSame('Custom description', $policy->resolve(' Custom description ', true, 'Page heading'));
        self::assertSame('', $policy->resolve(null, true, 'Page heading'));
    }

    public function test_heading_is_used_when_no_override_is_set(): void
    {
        $policy = new EffectiveAltTextPolicy;

        self::assertSame('Page heading', $policy->resolve(null, false, ' Page heading '));
        self::assertSame('', $policy->resolve(null, false, null));
    }
}
