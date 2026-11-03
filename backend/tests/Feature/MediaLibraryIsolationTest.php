<?php

declare(strict_types=1);

namespace Tests\\Feature;

use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Http\\UploadedFile;
use Illuminate\\Support\\Facades\\Storage;
use Modules\\Identity\\Application\\Account\\CurrentAccount;
use Modules\\Identity\\Application\\User\\BootstrapOwner;
use Modules\\Settings\\Domain\\Site\\SiteCountryCode;
use Tests\\TestCase;

final class MediaLibraryIsolationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
    }

    public function test_site_assets_and_folders_cannot_cross_tenant_boundaries(): void
    {
        [$firstOwner] = $this->owner('media-isolation-first@example.com');
        [$secondOwner] = $this->owner('media-isolation-second@example.com');

        $folder = $this->actingAs($firstOwner)->postJson('/api/v1/media/site/folders', [
            'name' => 'Private folder',
        ])->assertCreated();
        $folderId = (int) $folder->json('folder.id');

        $upload = $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('private.txt', 'first tenant only'),
        ])->assertCreated();
        $assetId = (int) $upload->json('asset.id');

        $this->actingAs($secondOwner)
            ->getJson('/api/v1/media/site/assets')
            ->assertOk()
            ->assertJsonCount(0, 'assets.data');

        $this->get('/api/v1/media/site/assets/'.$assetId.'/download')->assertNotFound();

        $this->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('foreign-folder.txt', 'must not be stored'),
            'folder_id' => $folderId,
        ])->assertNotFound()->assertJsonPath('error.code', 'FOLDER_NOT_FOUND');
    }

    public function test_site_and_user_libraries_return_only_their_own_assets(): void
    {
        [$owner] = $this->owner('media-library-separation@example.com');

        $this->actingAs($owner)->postJson('/api/v1/media/site/assets', [
            'file' => UploadedFile::fake()->createWithContent('site-only.txt', 'site asset'),
        ])->assertCreated();

        $this->postJson('/api/v1/media/user/assets', [
            'file' => UploadedFile::fake()->image('user-only.png', 64, 64)->mimeType('image/png'),
        ])->assertCreated();

        $siteAssets = $this->getJson('/api/v1/media/site/assets')
            ->assertOk()
            ->assertJsonCount(1, 'assets.data');
        $userAssets = $this->getJson('/api/v1/media/user/assets')
            ->assertOk()
            ->assertJsonCount(1, 'assets.data');

        self::assertSame('site-only.txt', $siteAssets->json('assets.data.0.name'));
        self::assertSame('user-only.png', $userAssets->json('assets.data.0.name'));
    }

    /** @return array{0: User, 1: string} */
    private function owner(string $email): array
    {
        $owner = app(BootstrapOwner::class)->execute('Media Isolation Owner', $email, 'password', SiteCountryCode::AZ);
        $account = app(CurrentAccount::class)->forUser((int) $owner->getAuthIdentifier());
        self::assertNotNull($account);

        return [$owner, (string) $account->tenant_id];
    }
}
