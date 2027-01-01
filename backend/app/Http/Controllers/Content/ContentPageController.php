<?php

declare(strict_types=1);

namespace App\Http\Controllers\Content;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Content\Application\Ownership\GetContentPageOwnershipHistory;
use Modules\Content\Application\Ownership\TransferContentPageOwnership;
use Modules\Content\Application\Page\ContentPageRepository;
use Modules\Content\Application\Page\DeleteContentPage;
use Modules\Content\Application\Page\GetContentPageModerationHistory;
use Modules\Content\Application\Page\ReviewContentPage;
use Modules\Content\Application\Page\SaveContentPage;
use Modules\Content\Application\Page\SubmitContentPage;
use Modules\Content\Domain\Page\ContentPage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Settings\Application\Site\SelectSiteType;
use Modules\Settings\Domain\Site\Capability;

final class ContentPageController extends Controller
{
    public function index(Request $request, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['pages' => array_map(static fn (ContentPage $page): array => $page->toArray(), $pages->listForTenant($installationKey))]);
    }

    public function show(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        $page = $pages->findForTenant($installationKey, $pageId);
        abort_if($page === null, 404, 'Page not found.');

        return response()->json(['page' => $page->toArray()]);
    }

    public function store(Request $request, CurrentAccount $accounts, SelectSiteType $siteTypes, SaveContentPage $savePage): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        $page = $savePage->execute($installationKey, $this->validatedAttributes($request, $installationKey), (int) $request->user()->getAuthIdentifier());
        abort_if($page === null, 500, 'Page creation failed.');

        return response()->json(['page' => $page->toArray()], 201);
    }

    public function update(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ContentPageRepository $pages, SaveContentPage $savePage): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        abort_if($pages->findForTenant($installationKey, $pageId) === null, 404, 'Page not found.');
        $page = $savePage->execute($installationKey, $this->validatedAttributes($request, $installationKey, $pageId), (int) $request->user()->getAuthIdentifier(), $pageId);
        abort_if($page === null, 404, 'Page not found.');

        return response()->json(['page' => $page->toArray()]);
    }

    public function submit(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, SubmitContentPage $submitPage): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['submission' => $submitPage->execute($installationKey, $pageId, (int) $request->user()->getAuthIdentifier())]);
    }

    public function review(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, ReviewContentPage $reviewPage): JsonResponse
    {
        $validated = $request->validate(['decision' => ['required', 'string', 'in:approve,reject'], 'note' => ['nullable', 'string', 'max:5000']]);
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['review' => $reviewPage->execute($installationKey, $pageId, (int) $request->user()->getAuthIdentifier(), $validated['decision'], $validated['note'] ?? null)]);
    }

    public function moderationHistory(
        Request $request,
        int $pageId,
        CurrentAccount $accounts,
        SelectSiteType $siteTypes,
        GetContentPageModerationHistory $moderationHistory,
    ): JsonResponse {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        $history = $moderationHistory->execute($installationKey, $pageId);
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
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        return response()->json(['history' => $ownershipHistory->execute($installationKey, $pageId)]);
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
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);

        $targetExists = DB::table('users')
            ->where('id', (int) $validated['new_owner_user_id'])
            ->where('status', 'active')
            ->whereNull('deleted_at')
            ->exists();
        abort_unless($targetExists, 404, 'Target user not found or inactive.');

        $result = $transferOwnership->execute(
            $installationKey,
            $pageId,
            (int) $validated['new_owner_user_id'],
            (int) $request->user()->getAuthIdentifier(),
        );

        return response()->json(['ownership' => $result]);
    }

    public function destroy(Request $request, int $pageId, CurrentAccount $accounts, SelectSiteType $siteTypes, DeleteContentPage $deletePage): JsonResponse
    {
        $installationKey = $this->installationKey($request, $accounts);
        $this->ensurePagesEnabled($installationKey, $siteTypes);
        abort_unless($deletePage->execute($installationKey, $pageId, (int) $request->user()->getAuthIdentifier()), 404, 'Page not found.');

        return response()->json(['deleted' => true]);
    }

    private function installationKey(Request $request, CurrentAccount $accounts): string
    {
        $account = $accounts->forUser((int) $request->user()->getAuthIdentifier());
        abort_if($account === null, 403, 'Account access denied.');

        return (string) $account->installationKey;
    }

    private function ensurePagesEnabled(string $installationKey, SelectSiteType $siteTypes): void
    {
        $profile = $siteTypes->current($installationKey);
        abort_unless($profile !== null && $profile->has(Capability::PAGES), 409, 'Pages are not enabled for this site.');
    }

    /** @return array{title: string, slug: string, blocks: list<array{type: string, data: array<string, mixed>}>, status: string} */
    private function validatedAttributes(Request $request, string $installationKey, ?int $pageId = null): array
    {
        $slugRule = Rule::unique('content_pages', 'slug');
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
