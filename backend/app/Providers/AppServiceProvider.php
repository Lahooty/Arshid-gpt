<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Identity\Application\Authorization\PermissionAssignmentRepository;
use Modules\Identity\Domain\Authorization\PermissionReducer;
use Modules\Identity\Infrastructure\Persistence\EloquentPermissionAssignmentRepository;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PermissionReducer::class);
        $this->app->bind(PermissionAssignmentRepository::class, EloquentPermissionAssignmentRepository::class);
    }

    public function boot(): void
    {
    }
}
