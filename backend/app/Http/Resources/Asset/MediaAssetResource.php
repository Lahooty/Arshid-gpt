<?php

declare(strict_types=1);

namespace App\Http\Resources\Asset;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property array<string, mixed> $resource */
final class MediaAssetResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $asset = is_array($this->resource) ? $this->resource : $this->resource->toArray();
        return [
            'id' => (int) ($asset['id'] ?? 0),
            'original_filename' => (string) ($asset['original_filename'] ?? $asset['original_name'] ?? ''),
            'mime_type' => (string) ($asset['mime_type'] ?? ''),
            'file_size' => (int) ($asset['file_size'] ?? $asset['byte_size'] ?? 0),
            'width' => $asset['width'] ?? null,
            'height' => $asset['height'] ?? null,
            'folder_id' => $asset['folder_id'] ?? null,
            'processing_status' => (string) ($asset['processing_status'] ?? 'pending'),
            'created_at' => $asset['created_at'] ?? null,
            'alt_override' => $asset['alt_override'] ?? null,
        ];
    }
}
