<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Asset\Infrastructure\Persistence\Models\SiteMediaAsset;

/** @extends Factory<SiteMediaAsset> */
final class SiteMediaAssetFactory extends Factory
{
    protected $model = SiteMediaAsset::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $name = fake()->words(3, true).'.jpg';

        return [
            'tenant_id' => (string) Str::uuid(),
            'folder_id' => null,
            'uploaded_by_user_id' => User::factory(),
            'original_name' => $name,
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'byte_size' => 1024,
            'checksum_sha256' => hash('sha256', (string) Str::uuid()),
            'width' => 640,
            'height' => 480,
            'storage_disk' => 'media-site',
            'original_path' => 'site-media/factory/'.Str::uuid().'.jpg',
            'processing_status' => 'pending',
            'metadata' => [],
        ];
    }
}
