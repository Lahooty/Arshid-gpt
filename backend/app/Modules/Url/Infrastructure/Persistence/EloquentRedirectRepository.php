<?php

declare(strict_types=1);

namespace Modules\\Url\\Infrastructure\\Persistence;

use Modules\\Url\\Domain\\Redirect\\Redirect;
use Modules\\Url\\Domain\\Redirect\\RedirectRepository;

final class EloquentRedirectRepository implements RedirectRepository
{
    public function save(Redirect $redirect): void
    {
        RedirectModel::query()->updateOrCreate(['id' => $redirect->id], [
            'source_path' => $redirect->sourcePath,
            'destination_path' => $redirect->destinationPath,
            'status_code' => $redirect->statusCode,
            'url_identity_id' => $redirect->urlIdentityId,
        ]);
    }

    public function findBySourcePath(string $sourcePath): ?Redirect
    {
        $model = RedirectModel::query()->where('source_path', $sourcePath)->first();
        return $model === null ? null : new Redirect(
            id: (string) $model->id,
            sourcePath: (string) $model->source_path,
            destinationPath: (string) $model->destination_path,
            statusCode: (int) $model->status_code,
            urlIdentityId: $model->url_identity_id,
        );
    }
}
