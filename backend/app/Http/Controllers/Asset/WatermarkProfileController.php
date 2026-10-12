<?php

declare(strict_types=1);

namespace App\Http\Controllers\Asset;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Asset\Domain\Media\WatermarkLevel;
use Modules\Identity\Application\Account\CurrentAccount;

final class WatermarkProfileController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $profiles = DB::table('media_watermark_profiles')->where('tenant_id', $tenantId)->whereNull('deleted_at')->orderByDesc('is_default')->orderBy('name')->get();

        return response()->json(['profiles' => $profiles]);
    }

    public function store(Request $request, CurrentAccount $accounts): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'scope_type' => ['sometimes', 'in:site,folder,user'],
            'scope_id' => ['nullable', 'integer', 'min:1'],
            'watermark_type' => ['required', 'in:text,image'],
            'level' => ['required', 'in:random,hard,light,super_light'],
            'text_content' => ['nullable', 'string', 'max:1000'],
            'logo_disk' => ['nullable', 'string', 'max:64'],
            'logo_path' => ['nullable', 'string', 'max:1024'],
            'opacity' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'size_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'margin_px' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'rotation_degrees' => ['sometimes', 'integer', 'min:-180', 'max:180'],
            'position_strategy' => ['sometimes', 'in:random,tiled,bottom-right,bottom-left,top-right,top-left,center'],
            'variants' => ['sometimes', 'array', 'min:1'],
            'variants.*' => ['string', 'in:thumbnail,medium,large,original'],
            'enabled' => ['sometimes', 'boolean'],
            'is_default' => ['sometimes', 'boolean'],
        ]);

        if ($validated['watermark_type'] === 'text' && blank($validated['text_content'] ?? null)) {
            abort(422, 'Text watermark requires text_content.');
        }
        if ($validated['watermark_type'] === 'image' && (blank($validated['logo_disk'] ?? null) || blank($validated['logo_path'] ?? null))) {
            abort(422, 'Image watermark requires a logo stored in a permitted media disk.');
        }

        $defaults = WatermarkLevel::from($validated['level'])->defaults();
        $record = DB::transaction(function () use ($tenantId, $validated, $defaults, $request): object {
            if (($validated['is_default'] ?? false) === true) {
                DB::table('media_watermark_profiles')->where('tenant_id', $tenantId)->update(['is_default' => false]);
            }

            $id = DB::table('media_watermark_profiles')->insertGetId([
                ...$defaults,
                ...$validated,
                'tenant_id' => $tenantId,
                'scope_type' => $validated['scope_type'] ?? 'site',
                'variants' => json_encode($validated['variants'] ?? ['thumbnail', 'medium', 'large'], JSON_THROW_ON_ERROR),
                'enabled' => $validated['enabled'] ?? false,
                'is_default' => $validated['is_default'] ?? false,
                'updated_by' => (int) $request->user()->getAuthIdentifier(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return DB::table('media_watermark_profiles')->where('id', $id)->first();
        });

        return response()->json(['profile' => $record], 201);
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }
}
