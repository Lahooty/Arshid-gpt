<?php

declare(strict_types=1);

namespace Modules\\Identity\\Domain\\Authorization;

use InvalidArgumentException;

/**
 * Determines which operational group workspaces are relevant to a site's type.
 *
 * Group codes are workspace/catalog classifications only; they do not grant
 * permissions. Owner and Super Admin remain governed by separate protected
 * authority workflows.
 */
final class SiteTypeGroupPolicy
{
    /** @var list<string> */
    private const COMMON_GROUPS = [
        '1060', '1070', '1080', '1090', '1100', '1120', '1130',
        '1160', '1170', '1180', '1190', '1200', '1210', '1220',
        '1230', '1240', '1270', '1280', '1300',
    ];

    /** @var array<string, list<string>> */
    private const SPECIALIZED_GROUPS = [
        'personal' => [],
        'corporate' => [],
        'commerce' => ['1020', '1030', '1040', '1050', '1110', '1140', '1150'],
        'service' => ['1020', '1030'],
        'education' => ['1030', '1250', '1260', '1290'],
        'news' => [],
    ];

    /** @return list<string> */
    public function availableGroupCodes(string $siteType): array
    {
        if (! array_key_exists($siteType, self::SPECIALIZED_GROUPS)) {
            throw new InvalidArgumentException('Unsupported site type: '.$siteType);
        }

        return array_values(array_unique([
            ...self::COMMON_GROUPS,
            ...self::SPECIALIZED_GROUPS[$siteType],
        ]));
    }

    public function allows(string $siteType, GroupCode $groupCode): bool
    {
        return in_array($groupCode->value, $this->availableGroupCodes($siteType), true);
    }

    /**
     * Return every directed migration path except a site's identity transition.
     *
     * @return list<array{from: string, to: string}>
     */
    public function migrationPaths(): array
    {
        $types = array_keys(self::SPECIALIZED_GROUPS);
        $paths = [];

        foreach ($types as $from) {
            foreach ($types as $to) {
                if ($from !== $to) {
                    $paths[] = ['from' => $from, 'to' => $to];
                }
            }
        }

        return $paths;
    }
}
