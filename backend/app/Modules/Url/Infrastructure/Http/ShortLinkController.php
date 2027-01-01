<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Http\RedirectResponse;
use Modules\Url\Domain\ShortLink\ShortLinkRepository;
use Modules\Url\Domain\Url\UrlIdentityRepository;

final readonly class ShortLinkController
{
    public function __construct(private ShortLinkRepository $shortLinks, private UrlIdentityRepository $identities) {}

    public function resolve(string $code): RedirectResponse
    {
        $shortLink = $this->shortLinks->findByCode($code);
        if ($shortLink === null) {
            abort(404);
        }
        $identity = $this->identities->findById($shortLink->urlIdentityId);
        if ($identity === null) {
            abort(404);
        }

        return redirect($identity->canonicalPath(), 302);
    }
}
