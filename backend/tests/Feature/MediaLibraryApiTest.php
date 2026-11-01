<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Identity\Application\Account\CurrentAccount;
use Modules\Identity\Application\User\BootstrapOwner;
use Modules\Settings\Domain\Site\SiteCountryCode;
use Tests\TestCase;

final class MediaLibraryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }

    public function test_owner_can_upload_list_download_update_and_soft_delete_a_private_image(): void
    {
        [$owner, $tenantId] = $this->owner('media-owner@example.com');
        $image = UploadedFile::fake()->image('profile.jpg', 64, 48)->mimeType('image/jpeg');

        $upload = $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => $image,
            'alt' => 'نمونه تصویر',
        ])->assertCreated()->assertJsonPath('message', 'فایل با موفقیت بارگذاری شد.')
            ->assertJsonPath('asset.mime_type', 'image/webp')
            ->assertJsonPath('asset.extension', 'webp');

        $id = (int) $upload->json('asset.id');
        $this->getJson('/api/v1/media/site/assets')->assertOk()->assertJsonPath('assets.data.0.id', $id);
        $download = $this->get('/api/v1/media/site/assets/'.$id.'/download')->assertOk();
        self::assertSame('nosniff', $download->headers->get('X-Content-Type-Options'));
        $this->patchJson('/api/v1/media/site/assets/'.$id, ['alt' => 'متن جایگزین جدید'])->assertOk()->assertJsonPath('asset.alt', 'متن جایگزین جدید');
        $this->deleteJson('/api/v1/media/site/assets/'.$id)->assertOk();
        $this->getJson('/api/v1/media/site/assets')->assertOk()->assertJsonCount(0, 'assets.data');
        $this->postJson('/api/v1/media/site/assets/'.$id.'/restore')->assertOk();
        self::assertEqualsCanonicalizing(
            ['asset.uploaded', 'asset.downloaded', 'asset.updated', 'asset.deleted', 'asset.restored'],
            DB::table('site_media_audit_events')->where('tenant_id', $tenantId)->pluck('action')->all(),
        );
    }

    public function test_user_media_is_private_to_the_owner(): void
    {
        [$first] = $this->owner('media-first@example.com');
        [$second] = $this->owner('media-second@example.com');
        $this->actingAs($first)->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('notes.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF"),
        ])->assertCreated();

        $id = (int) $this->getJson('/api/v1/media/user/assets')->json('assets.data.0.id');
        $this->actingAs($second)->getJson('/api/v1/media/user/assets')->assertOk()->assertJsonCount(0, 'assets.data');
        $this->actingAs($second)->get('/api/v1/media/user/assets/'.$id.'/download')->assertNotFound();
    }

    public function test_upload_rejects_unsupported_svg_and_oversized_files(): void
    {
        [$owner] = $this->owner('media-validation@example.com');
        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('vector.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        ])->assertStatus(415)->assertJsonPath('error.code', 'FILE_REJECTED_SECURITY');

        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->create('large.pdf', 12000, 'application/pdf'),
        ])->assertStatus(413)->assertJsonPath('error.code', 'FILE_TOO_LARGE');
    }

    public function test_upload_idempotency_key_does_not_create_duplicate_assets(): void
    {
        [$owner] = $this->owner('media-idempotent@example.com');
        $payload = ['file' => UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF")];
        $this->actingAs($owner)->withHeader('Idempotency-Key', 'request-key-0001')->postJson('/api/v1/media/site/assets', $payload)->assertCreated();
        $this->withHeader('Idempotency-Key', 'request-key-0001')->postJson('/api/v1/media/site/assets', $payload)->assertOk();
        $this->getJson('/api/v1/media/site/assets')->assertJsonCount(1, 'assets.data');
    }

    public function test_folder_creation_and_non_empty_folder_delete_protection(): void
    {
        [$owner] = $this->owner('media-folder@example.com');
        $folder = $this->actingAs($owner)->postJson('/api/v1/media/user/folders', [
            'name' => 'کلاس ریاضی',
            'context_type' => 'class',
            'context_id' => 'class-01',
        ])->assertCreated();
        $folderId = (int) $folder->json('folder.id');
        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->createWithContent('notes.txt', 'valid plain text content'),
            'folder_id' => $folderId,
        ])->assertCreated();
        $this->deleteJson('/api/v1/media/user/folders/'.$folderId)->assertStatus(409)->assertJsonPath('error.code', 'FOLDER_NOT_EMPTY');
    }

    public function test_media_routes_enforce_library_specific_permissions_and_separate_read_from_write(): void
    {
        [, $tenantId] = $this->owner('media-permissions@example.com');
        $member = User::factory()->create(['name' => 'Media Member']);
        DB::table('identity_memberships')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($member)->getJson('/api/v1/media/site/assets')->assertForbidden();
        $this->getJson('/api/v1/media/user/assets')->assertForbidden();
        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'media content'),
        ])->assertForbidden();
        $this->patchJson('/api/v1/media/site/settings', ['max_file_bytes' => 2048])->assertForbidden();

        $viewPermissionId = DB::table('identity_permissions')->where('key', 'site_media.assets.view')->value('id');
        self::assertNotNull($viewPermissionId);

        DB::table('identity_user_permission_overrides')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $member->id,
            'permission_id' => $viewPermissionId,
            'effect' => 'allow',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->getJson('/api/v1/media/site/assets')->assertOk();
        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('report.txt', 'media content'),
        ])->assertForbidden();
        $this->patchJson('/api/v1/media/site/settings', ['max_file_bytes' => 2048])->assertForbidden();
    }
}
