<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use Modules\Asset\Domain\Media\LibraryType;

final class UserWatermarkController extends AbstractWatermarkController
{
    protected function libraryType(): LibraryType
    {
        return LibraryType::USER;
    }
}
