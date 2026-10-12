<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Modules\Asset\Application\Media\WatermarkPresetService;
use Modules\Asset\Domain\Media\LibraryType;
use Modules\Identity\Application\Account\CurrentAccount;

abstract class AbstractWatermarkController extends Controller
{
    abstract protected function libraryType(): LibraryType;

    public function index(Request $request, CurrentAccount $accounts, WatermarkPresetService $presets): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);

        return response()->json(['profiles' => $presets->list($tenantId, $this->libraryType(), $ownerId)]);
    }

    public function store(Request $request, CurrentAccount $accounts, WatermarkPresetService $presets): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $input = $this->validated($request);
        $config = $input['config'] ?? [];

        if (isset($input['opacity'])) {
            $config['opacity'] = (float) $input['opacity'] / 100;
        }

        foreach (['size_percent', 'margin_px', 'position_strategy', 'rotation', 'variants'] as $key) {
            if (array_key_exists($key, $input)) {
                $config[$key] = $input[$key];
            }
        }

        $input['config'] = $config;

        return response()->json([
            'profile' => $presets->store(
                $tenantId,
                (int) $request->user()->getAuthIdentifier(),
                $this->libraryType(),
                $ownerId,
                $input,
            ),
        ], 201);
    }

    public function update(Request $request, int $presetId, CurrentAccount $accounts, WatermarkPresetService $presets): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $input = $this->validated($request, false);
        $config = $input['config'] ?? [];

        if (isset($input['opacity'])) {
            $config['opacity'] = (float) $input['opacity'] / 100;
        }

        foreach (['size_percent', 'margin_px', 'position_strategy', 'rotation', 'variants'] as $key) {
            if (array_key_exists($key, $input)) {
                $config[$key] = $input[$key];
            }
        }

        if ($config !== []) {
            $input['config'] = $config;
        }

        return response()->json([
            'profile' => $presets->update(
                $tenantId,
                (int) $request->user()->getAuthIdentifier(),
                $this->libraryType(),
                $ownerId,
                $presetId,
                $input,
            ),
        ]);
    }

    public function preview(Request $request, CurrentAccount $accounts, WatermarkPresetService $presets): Response
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $input = $request->validate([
            'sample_asset_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:text,image'],
            'level' => ['required', 'in:random,hard,light,super_light'],
            'text' => ['required_if:kind,text', 'nullable', 'string', 'max:1000'],
            'logo_asset_id' => ['required_if:kind,image', 'nullable', 'integer', 'min:1'],
            'opacity' => ['sometimes', 'numeric', 'min:1', 'max:100'],
            'size_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'margin_px' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'rotation' => ['sometimes', 'integer', 'min:-180', 'max:180'],
            'position_strategy' => ['sometimes', 'in:random,tiled,bottom-right,bottom-left,top-right,top-left,center'],
            'variants' => ['sometimes', 'array', 'min:1'],
            'variants.*' => ['string', 'in:thumbnail,medium,large,original'],
        ]);
        $config = [];

        if (isset($input['opacity'])) {
            $config['opacity'] = (float) $input['opacity'] / 100;
        }

        foreach (['size_percent', 'margin_px', 'rotation', 'position_strategy', 'variants'] as $key) {
            if (array_key_exists($key, $input)) {
                $config[$key] = $input[$key];
            }
        }

        $input['config'] = $config;
        $bytes = $presets->preview(
            $tenantId,
            (int) $request->user()->getAuthIdentifier(),
            $this->libraryType(),
            $ownerId,
            $input,
        );

        return response($bytes, 200, [
            'Content-Type' => 'image/webp',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, int $presetId, CurrentAccount $accounts, WatermarkPresetService $presets): JsonResponse
    {
        [$tenantId, $ownerId] = $this->context($request, $accounts);
        $presets->delete($tenantId, (int) $request->user()->getAuthIdentifier(), $this->libraryType(), $ownerId, $presetId);

        return response()->json(['deleted' => true]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $required = true): array
    {
        return $request->validate([
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:120'],
            'kind' => [$required ? 'required' : 'sometimes', 'in:text,image'],
            'level' => [$required ? 'required' : 'sometimes', 'in:random,hard,light,super_light'],
            'text' => ['nullable', 'string', 'max:1000'],
            'logo_asset_id' => ['nullable', 'integer', 'min:1'],
            'folder_id' => ['nullable', 'integer', 'min:1'],
            'opacity' => ['sometimes', 'numeric', 'min:1', 'max:100'],
            'size_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'margin_px' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'rotation' => ['sometimes', 'integer', 'min:-180', 'max:180'],
            'position_strategy' => ['sometimes', 'in:random,tiled,bottom-right,bottom-left,top-right,top-left,center'],
            'variants' => ['sometimes', 'array', 'min:1'],
            'variants.*' => ['string', 'in:thumbnail,medium,large,original'],
            'config' => ['sometimes', 'array'],
            'is_default' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array{string, int|null} */
    private function context(Request $request, CurrentAccount $accounts): array
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return [
            (string) $account->tenant_id,
            $this->libraryType() === LibraryType::USER ? (int) $request->user()->getAuthIdentifier() : null,
        ];
    }
}
