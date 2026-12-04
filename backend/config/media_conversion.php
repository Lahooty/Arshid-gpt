<?php

declare(strict_types=1);

return [
    'ffmpeg_binary' => env('MEDIA_FFMPEG_BINARY', 'ffmpeg'),
    'ffprobe_binary' => env('MEDIA_FFPROBE_BINARY', 'ffprobe'),
    'libreoffice_binary' => env('MEDIA_LIBREOFFICE_BINARY', 'soffice'),
    'timeout_seconds' => (int) env('MEDIA_CONVERSION_TIMEOUT', 300),
];
