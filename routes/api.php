<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\SiteRegionController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/regions', [SiteRegionController::class, 'index'])
    ->name('settings.regions.index');
