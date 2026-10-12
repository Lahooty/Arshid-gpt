<?php

declare(strict_types=1);

namespace App\Http\Resources\Asset;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MediaFolderResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $folder = is_array($this->resource) ? $this->resource : $this->resource->toArray();
        return [
            'id' => (int) ($folder['id'] ?? 0),
            'parent_id' => isset($folder['parent_id']) ? (int) $folder['parent_id'] : null,
            'name' => (string) ($folder['name'] ?? ''),
            'slug' => (string) ($folder['slug'] ?? ''),
            'sort_order' => (int) ($folder['sort_order'] ?? 0),
        ];
    }
}
