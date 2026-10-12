<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        'media-site' => [
            'driver' => env('MEDIA_SITE_DRIVER', 'local'),
            'root' => env('MEDIA_SITE_ROOT', storage_path('app/private/media/site')),
            'key' => env('MEDIA_SITE_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('MEDIA_SITE_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('MEDIA_SITE_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
            'bucket' => env('MEDIA_SITE_BUCKET', env('AWS_BUCKET')),
            'url' => env('MEDIA_SITE_URL', env('AWS_URL')),
            'endpoint' => env('MEDIA_SITE_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('MEDIA_SITE_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ],

        'media-user' => [
            'driver' => env('MEDIA_USER_DRIVER', 'local'),
            'root' => env('MEDIA_USER_ROOT', storage_path('app/private/media/users')),
            'key' => env('MEDIA_USER_KEY', env('AWS_ACCESS_KEY_ID')),
            'secret' => env('MEDIA_USER_SECRET', env('AWS_SECRET_ACCESS_KEY')),
            'region' => env('MEDIA_USER_REGION', env('AWS_DEFAULT_REGION', 'us-east-1')),
            'bucket' => env('MEDIA_USER_BUCKET', env('AWS_BUCKET')),
            'url' => env('MEDIA_USER_URL', env('AWS_URL')),
            'endpoint' => env('MEDIA_USER_ENDPOINT', env('AWS_ENDPOINT')),
            'use_path_style_endpoint' => env('MEDIA_USER_USE_PATH_STYLE_ENDPOINT', env('AWS_USE_PATH_STYLE_ENDPOINT', false)),
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
