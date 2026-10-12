<?php

declare(strict_types=1);

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Asset\Application\Media\MediaLibraryService;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Application\Page\SaveContentPage;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\Capability;

final class ContentPageController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);

        return response()->json(['pages' => array_map(static fn (ContentPage $page): array => $page->toArray(), $pages->listForTenant($tenantId))]);
    }

    public function show(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        $page = $pages->findForTenant($tenantId, $pageId);
        abort_if($page === null, 404, 'Page not found.');

        return response()->json(['page' => $page->toArray()]);
    }

    public function store(Request $request, CurrentAccount $accounts, SelectSiteType $siteTypes, SaveContentPage $savePage, MediaLibraryService $media): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        $attributes = $this->validatedAttributes($request, $tenantId);
        $usages = $this->validatedMediaUsages($request);

        $page = DB::transaction(function () use ($tenantId, $attributes, $usages, $savePage, $media, $request): ?ContentPage {
            $saved = $savePage->execute($tenantId, $attributes);
            abort_if($saved === null, 500, 'Page creation failed.');
            $this->recordMediaUsages($tenantId, (int) $request->user()->getAuthIdentifier(), (int) $saved->id, $usages, $media);
            return $saved;
        });

        abort_if($page === null, 500, 'Page creation failed.');
        return response()->json(['page' => $page->toArray()], 201);
    }

    public function update(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages, SaveContentPage $savePage, MediaLibraryService $media): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        abort_if($pages->findForTenant($tenantId, $pageId) === null, 404, 'Page not found.');
        $attributes = $this->validatedAttributes($request, $tenantId, $pageId);
        $usages = $this->validatedMediaUsages($request);

        $page = DB::transaction(function () use ($tenantId, $attributes, $usages, $savePage, $media, $request, $pageId): ?ContentPage {
            $saved = $savePage->execute($tenantId, $attributes, $pageId);
            abort_if($saved === null, 404, 'Page not found.');
            $this->recordMediaUsages($tenantId, (int) $request->user()->getAuthIdentifier(), $pageId, $usages, $media);
            return $saved;
        });

        abort_if($page === null, 404, 'Page not found.');
        return response()->json(['page' => $page->toArray()]);
    }

    public function destroy(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        abort_unless($pages->deleteForTenant($tenantId, $pageId), 404, 'Page not found.');

        return response()->json(['deleted' => true]);
    }

    private function tenantId(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->tenant_id;
    }

    private function ensurePagesEnabled(string $tenantId, SelectSiteType $siteTypes): void
    {
        $profile = $siteTypes->current($tenantId);
        abort_unless($profile !== null && $profile->has(Capability::PAGES), 409, 'Pages are not enabled for this site.');
    }

    /** @return list<array{asset_id:int,usage_key:string,alt_mode:string,previous_usage_id?:int,alt?:string}> */
    private function validatedMediaUsages(Request $request): array
    {
        $validated = $request->validate([
            'media_usages' => ['sometimes', 'array', 'max:100'],
            'media_usages.*.asset_id' => ['required', 'integer', 'min:1'],
            'media_usages.*.usage_key' => ['required', 'string', 'max:100'],
            'media_usages.*.alt_mode' => ['required', 'string', 'in:previous,h1,manual'],
            'media_usages.*.previous_usage_id' => ['required_if:media_usages.*.alt_mode,previous', 'nullable', 'integer', 'min:1'],
            'media_usages.*.alt' => ['required_if:media_usages.*.alt_mode,h1,manual', 'nullable', 'string', 'max:2000'],
        ]);

        return array_values($validated['media_usages'] ?? []);
    }

    /** @param list<array{asset_id:int,usage_key:string,alt_mode:string,previous_usage_id?:int,alt?:string}> $usages */
    private function recordMediaUsages(string $tenantId, int $actorId, int $pageId, array $usages, MediaLibraryService $media): void
    {
        foreach ($usages as $usage) {
            $media->saveAltUsage(
                $tenantId,
                $actorId,
                (int) $usage['asset_id'],
                'content_page',
                (string) $pageId,
                (string) $usage['usage_key'],
                (string) $usage['alt_mode'],
                isset($usage['previous_usage_id']) ? (int) $usage['previous_usage_id'] : null,
                isset($usage['alt']) ? (string) $usage['alt'] : null,
            );
        }
    }

    /** @return array{title: string, slug: string, blocks: list<array{type: string, data: array<string, mixed>}>, status: string} */
    private function validatedAttributes(Request $request, string $tenantId, ?int $pageId = null): array
    {
        $slugRule = Rule::unique('content_pages', 'slug')->where(static fn (Builder $query): Builder => $query->where('tenant_id', $tenantId));
        if ($pageId !== null) {
            $slugRule->ignore($pageId);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slugRule],
            'blocks' => ['required', 'array', 'min:1', 'max:100'],
            'blocks.*.type' => ['required', 'string', 'in:hero,text,faq,cta,gallery,product_grid,contact_form,testimonial'],
            'blocks.*.data' => ['required', 'array'],
            'status' => ['sometimes', 'string', 'in:draft,published'],
        ]);
        /** @var list<array{type: string, data: array<string, mixed>}> $blocks */
        $blocks = $validated['blocks'];

        return [
            'title' => (string) $validated['title'],
            'slug' => (string) $validated['slug'],
            'blocks' => $blocks,
            'status' => (string) ($validated['status'] ?? 'draft'),
        ];
    }
}
