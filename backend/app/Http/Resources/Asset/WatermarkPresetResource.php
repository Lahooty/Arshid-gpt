<?php

declare(strict_types=1);

namespace App\Http\Resources\Asset;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class WatermarkPresetResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $preset = is_array($this->resource) ? $this->resource : (array) $this->resource;
        $config = $preset['config'] ?? [];
        if (is_string($config)) $config = json_decode($config, true) ?: [];
        return [
            'id' => (int) ($preset['id'] ?? 0),
            'name' => (string) ($preset['name'] ?? ''),
            'kind' => (string) ($preset['kind'] ?? 'text'),
            'level' => (string) ($preset['level'] ?? 'light'),
            'text' => $preset['text'] ?? null,
            'logo_asset_id' => isset($preset['logo_asset_id']) ? (int) $preset['logo_asset_id'] : null,
            'config' => is_array($config) ? $config : [],
            'is_default' => (bool) ($preset['is_default'] ?? false),
            'config_version' => (int) ($preset['config_version'] ?? 1),
        ];
    }
}
