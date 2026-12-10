<?php

declare(strict_types=1);

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Content\Application\Ownership\GetContentPageOwnershipHistory;
use Modules\Content\Application\Ownership\TransferContentPageOwnership;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Application\Page\GetContentPageModerationHistory;
use Modules\Content\Application\Page\DeleteContentPage;
use Modules\Content\Application\Page\SaveContentPage;
use Modules\Content\Application\Page\SubmitContentPage;
use Modules\Content\Application\Page\ReviewContentPage;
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

    public function store(Request $request, CurrentAccount $accounts, SelectSiteType $siteTypes, SaveContentPage $savePage): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        $page = $savePage->execute($tenantId, $this->validatedAttributes($request, $tenantId), (int) $request->user()->getAuthIdentifier());
        abort_if($page === null, 500, 'Page creation failed.');

        return response()->json(['page' => $page->toArray()], 201);
    }

    public function update(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages, SaveContentPage $savePage): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        abort_if($pages->findForTenant($tenantId, $pageId) === null, 404, 'Page not found.');
        $page = $savePage->execute($tenantId, $this->validatedAttributes($request, $tenantId, $pageId), (int) $request->user()->getAuthIdentifier(), $pageId);
        abort_if($page === null, 404, 'Page not found.');

        return response()->json(['page' => $page->toArray()]);
    }

    public function submit(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, SubmitContentPage $submitPage): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        return response()->json(['submission' => $submitPage->execute($tenantId, $pageId, (int) $request->user()->getAuthIdentifier())]);
    }

    public function review(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ReviewContentPage $reviewPage): JsonResponse
    {
        $validated = $request->validate(['decision' => ['required', 'string', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:5000']]);
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        return response()->json(['review' => $reviewPage->execute($tenantId, $pageId, (int) $request->user()->getAuthIdentifier(), $validated['decision'], $validated['note'] ?? null)]);
    }

    public function moderationHistory(
        Request $request,
        int $pageId,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        GetContentPageModerationHistory $moderationHistory,
    ): JsonResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        $history = $moderationHistory->execute($tenantId, $pageId);
        abort_if($history === null, 404, 'Page not found.');

        return response()->json(['history' => $history]);
    }

    public function ownershipHistory(
        Request $request,
        int $pageId,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        GetContentPageOwnershipHistory $ownershipHistory,
    ): JsonResponse {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);

        return response()->json(['history' => $ownershipHistory->execute($tenantId, $pageId)]);
    }

    public function transferOwnership(
        Request $request,
        int $pageId,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        TransferContentPageOwnership $transferOwnership,
    ): JsonResponse {
        $validated = $request->validate([
            'new_owner_user_id' => ['required', 'integer', 'min:1'],
        ]);
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);

        $targetAccount = $accounts->forUser((int) $validated['new_owner_user_id']);
        abort_if($targetAccount === null || (string) $targetAccount->tenant_id !== $tenantId, 404, 'Target member not found in this account.');

        $result = $transferOwnership->execute(
            $tenantId,
            $pageId,
            (int) $validated['new_owner_user_id'],
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['ownership' => $result]);
    }

    public function destroy(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, DeleteContentPage $deletePage): JsonResponse
    {
        $tenantId = $this->tenantId($request, $accounts);
        $this->ensurePagesEnabled($tenantId, $siteTypes);
        abort_unless($deletePage->execute($tenantId, $pageId, (int) $request->user()->getAuthIdentifier()), 404, 'Page not found.');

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
