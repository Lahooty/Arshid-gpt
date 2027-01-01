<?php

declare(strict_types=1);

namespace Modules\Settings\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $entity_type
 * @property string $name
 * @property string|null $registration_number
 * @property string|null $national_id
 * @property string|null $contact_name
 * @property string $address
 * @property string $phone
 * @property string|null $landline
 * @property string|null $email
 * @property int|null $employee_count
 */
final class BusinessProfileRecord extends Model
{
    protected $table = 'business_profiles';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['employee_count' => 'integer'];
    }
}
