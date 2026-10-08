<?php

declare(strict_types=1);

namespace Modules\Url\Infrastructure\Http;

use Illuminate\Http\Response;
use Modules\Url\Application\SitemapService;

final readonly class SitemapController
{
    public function __construct(
        private SitemapService $sitemaps,
    ) {}

    public function index(): Response
    {
        $tenantId = TenantId::fromRequest(request());
        $types = $this->sitemaps->contentTypes($tenantId);
        $base = rtrim(request()->getSchemeAndHttpHost(), '/');
        $items = '';

        foreach ($types as $type) {
            $items .= '<sitemap><loc>'.htmlspecialchars($base.'/sitemap/'.$type.'.xml', ENT_XML1).'</loc></sitemap>';
        }

        return response(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .$items
            .'</sitemapindex>',
            200,
            ['Content-Type' => 'application/xml; charset=UTF-8'],
        );
    }

    public function content(string $contentType): Response
    {
        $tenantId = TenantId::fromRequest(request());
        $entries = $this->sitemaps->entries($tenantId, $contentType);
        $base = rtrim(request()->getSchemeAndHttpHost(), '/');
        $xml = '';

        foreach ($entries as $entry) {
            $xml .= '<url><loc>'.htmlspecialchars($base.$entry->canonicalPath(), ENT_XML1).'</loc>';

            if ($entry->lastModifiedAt !== null) {
                $xml .= '<lastmod>'.htmlspecialchars($entry->lastModifiedAt->format(DATE_ATOM), ENT_XML1).'</lastmod>';
            }

            $xml .= '</url>';
        }

        return response(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'
            .$xml
            .'</urlset>',
            200,
            ['Content-Type' => 'application/xml; charset=UTF-8'],
        );
    }
}
