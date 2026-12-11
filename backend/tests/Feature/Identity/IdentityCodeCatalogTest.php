<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Application\Responsibility\ResponsibilityTemplates;
use Modules\Identity\Domain\Authorization\GroupCode;
use Tests\TestCase;

final class IdentityCodeCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_contains_every_group_code_and_maps_class_manager_to_1290(): void
    {
        $rows = DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->get()
            ->keyBy('code');

        foreach (GroupCode::cases() as $groupCode) {
            self::assertTrue($rows->has($groupCode->value), 'Missing group code '.$groupCode->value);
            self::assertSame($groupCode->label(), $rows->get($groupCode->value)->label);
        }

        self::assertCount(31, $rows);
        self::assertSame('Class Scheduling and Management', $rows->get('1290')->label);
        self::assertSame('active', $rows->get('1290')->status);
        self::assertTrue((bool) $rows->get('1290')->is_assignable);
        self::assertSame('General Site Member', $rows->get('1300')->label);
        self::assertSame('active', $rows->get('1300')->status);
        self::assertFalse($rows->has('1310'));
    }

    public function test_every_builtin_responsibility_template_has_a_catalog_entry_and_valid_group_mapping(): void
    {
        $templates = DB::table('identity_code_catalog')
            ->where('namespace', 'responsibility_template')
            ->get();

        self::assertCount(32, $templates);

        $groups = DB::table('identity_code_catalog')
            ->where('namespace', 'group')
            ->where('status', 'active')
            ->pluck('code')
            ->all();
        $catalogByCode = $templates->keyBy('code');
        $runtimeTemplates = app(ResponsibilityTemplates::class)->index();

        self::assertCount(32, $runtimeTemplates);

        foreach ($runtimeTemplates as $runtimeTemplate) {
            self::assertTrue(
                $catalogByCode->has($runtimeTemplate['code']),
                sprintf('Template "%s" is missing from the code catalog.', $runtimeTemplate['code']),
            );

            $catalogTemplate = $catalogByCode->get($runtimeTemplate['code']);
            $metadata = json_decode((string) $catalogTemplate->metadata, true, flags: JSON_THROW_ON_ERROR);
            $groupCode = $metadata['group_code'] ?? null;

            self::assertSame($runtimeTemplate['name'], $catalogTemplate->label);
            self::assertNotNull($runtimeTemplate['group_code'], sprintf('Template "%s" has no primary group code.', $runtimeTemplate['code']));
            self::assertNotNull($groupCode, sprintf('Catalog entry "%s" has no primary group code.', $runtimeTemplate['code']));
            self::assertSame($runtimeTemplate['group_code'], $groupCode);

            self::assertContains(
                $groupCode,
                $groups,
                sprintf('Template "%s" points to an unknown or inactive group code.', $runtimeTemplate['code']),
            );
        }

        self::assertTrue($catalogByCode->has('content-publisher'));
        self::assertTrue($catalogByCode->has('warehouse-manager'));
        self::assertTrue($catalogByCode->has('refund-reviewer'));
        self::assertTrue($catalogByCode->has('general-site-member'));
    }

    public function test_group_and_template_namespaces_can_reuse_labels_without_code_collisions(): void
    {
        self::assertSame(
            0,
            DB::table('identity_code_catalog')
                ->select('namespace', 'code')
                ->groupBy('namespace', 'code')
                ->havingRaw('COUNT(*) > 1')
                ->count(),
        );
    }
}
