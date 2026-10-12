<?php

declare(strict_types=1);

return [
    /*
     * Separate disks are mandatory: never point these at the same root.
     * S3/MinIO can be configured by changing disk names in environment.
     */
    'disks' => [
        'site' => env('MEDIA_SITE_DISK', 'media-site'),
        'user' => env('MEDIA_USER_DISK', 'media-user'),
    ],
    'limits' => [
        'max_file_size_kb' => (int) env('MEDIA_MAX_FILE_SIZE_KB', 51200),
        'max_files_per_request' => (int) env('MEDIA_MAX_FILES_PER_REQUEST', 20),
        'allowed_mimes' => array_values(array_filter(explode(',', (string) env(
            'MEDIA_ALLOWED_MIMES',
            'image/jpeg,image/png,image/webp,image/gif,image/avif,video/mp4,video/webm,application/pdf'
        )))),
        'image_max_width' => (int) env('MEDIA_IMAGE_MAX_WIDTH', 12000),
        'image_max_height' => (int) env('MEDIA_IMAGE_MAX_HEIGHT', 12000),
    ],
    'variants' => [
        'thumbnail' => ['width' => 320, 'height' => 320, 'fit' => 'cover', 'format' => 'webp'],
        'medium' => ['width' => 960, 'height' => 960, 'fit' => 'contain', 'format' => 'webp'],
        'large' => ['width' => 1920, 'height' => 1920, 'fit' => 'contain', 'format' => 'webp'],
        'original' => ['width' => 0, 'height' => 0, 'fit' => 'original', 'format' => 'webp'],
    ],
    'cdn' => [
        'site_base_url' => env('MEDIA_SITE_CDN_URL'),
        'user_base_url' => env('MEDIA_USER_CDN_URL'),
        'signed_urls' => (bool) env('MEDIA_CDN_SIGNED_URLS', true),
    ],
    'watermark_levels' => [
        'random' => ['opacity' => 45, 'size_percent' => 20, 'position_strategy' => 'random'],
        'hard' => ['opacity' => 78, 'size_percent' => 58, 'position_strategy' => 'tiled'],
        'light' => ['opacity' => 35, 'size_percent' => 24, 'position_strategy' => 'bottom-right'],
        'super_light' => ['opacity' => 12, 'size_percent' => 12, 'position_strategy' => 'bottom-right'],
    ],
];
