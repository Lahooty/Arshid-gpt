<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\SiteRegionController;
use App\Http\Controllers\Settings\VisitorSettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/regions', [SiteRegionController::class, 'index'])
    ->name('settings.regions.index');

Route::get('/v1/visitor/settings', [VisitorSettingsController::class, 'show'])
    ->name('settings.visitor.show');

Route::post('/v1/visitor/settings', [VisitorSettingsController::class, 'update'])
    ->name('settings.visitor.update');
