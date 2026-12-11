<?php

declare(strict_types=1);

use App\Http\Controllers\Identity\SetupController;
use Illuminate\Support\Facades\Route;
use Modules\Url\Infrastructure\Http\ShortLinkController;
use Modules\Url\Infrastructure\Http\SitemapController;
use Modules\Url\Infrastructure\Http\UrlResolutionController;

Route::get('/setup', [SetupController::class, 'status'])->name('setup.status');
Route::post('/setup', [SetupController::class, 'store'])->middleware('throttle:5,1')->name('setup.store');

Route::get('/', function () {
    return view('welcome');
});

Route::get('/sitemap.xml', [SitemapController::class, 'index'])
    ->name('url.sitemap.index');

Route::get('/sitemap/{contentType}.xml', [SitemapController::class, 'content'])
    ->where('contentType', '[a-z0-9-]+')
    ->name('url.sitemap.content');

Route::get('/s/{code}', [ShortLinkController::class, 'resolve'])
    ->where('code', '[A-Za-z0-9]+')
    ->name('url.short-link.resolve');

Route::get('/{contentType}/{slug}/{publicId}', [UrlResolutionController::class, 'canonical'])
    ->where([
        'contentType' => '[a-z0-9-]+',
        'slug' => '[^/]+',
        'publicId' => '[0-9A-HJKMNP-TV-Z]{26}',
    ])
    ->name('url.canonical');

Route::get('/{contentType}/{publicId}', [UrlResolutionController::class, 'fallback'])
    ->where([
        'contentType' => '[a-z0-9-]+',
        'publicId' => '[0-9A-HJKMNP-TV-Z]{26}',
    ])
    ->name('url.fallback');

Route::get('/{path}', [UrlResolutionController::class, 'path'])
    ->where('path', '.*')
    ->name('url.pattern');
