<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Person;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Domain\Person\Person;

final class PersistPerson
{
    public function execute(Person $person): void
    {
        $exists = DB::table('persons')->where('id', $person->id)->exists();
        if ($exists) {
            return;
        }

        DB::table('persons')->insert([
            'id' => $person->id,
            'country_code' => $person->countryCode->value,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
