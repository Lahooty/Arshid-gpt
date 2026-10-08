<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Persistence;

use Modules\Url\Domain\ShortLink\ShortLink;
use Modules\Url\Domain\ShortLink\ShortLinkRepository;

final class EloquentShortLinkRepository implements ShortLinkRepository
{
    public function save(ShortLink $shortLink): void
    {
        ShortLinkModel::query()->updateOrCreate(
            [
                'id' => $shortLink->id,
                'tenant_id' => $shortLink->tenantId,
            ],
            [
                'code' => $shortLink->code,
                'url_identity_id' => $shortLink->urlIdentityId,
            ],
        );
    }

    public function findByCode(string $tenantId, string $code): ?ShortLink
    {
        $model = ShortLinkModel::query()
            ->where('tenant_id', $tenantId)
            ->where('code', $code)
            ->first();

        return $model === null ? null : new ShortLink(
            id: (string) $model->id,
            tenantId: (string) $model->tenant_id,
            code: (string) $model->code,
            urlIdentityId: (string) $model->url_identity_id,
        );
    }
}
