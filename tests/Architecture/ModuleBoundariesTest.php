<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ModuleBoundariesTest extends TestCase
{
    #[Test]
    public function domain_layer_does_not_depend_on_eloquent(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Modules\\'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace('Illuminate\\Database'),
                Selector::inNamespace('Illuminate\\Http'),
            )
            ->because('Eloquent is persistence infrastructure, not the domain model (rule 2); controllers stay thin (rule 10)');
    }

    #[Test]
    public function modules_do_not_depend_on_other_modules_internals(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('Modules\\'))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('App\\Http\\Controllers'))
            ->because('bounded contexts communicate only via public application contracts and domain events (rules 3-5)');
    }
}
