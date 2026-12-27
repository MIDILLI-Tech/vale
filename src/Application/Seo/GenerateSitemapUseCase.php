<?php

declare(strict_types=1);

namespace ValeApp\Application\Seo;

use ValeApp\Domain\Content\Entity\ContentType;
use ValeApp\Domain\Content\Repository\ContentTypeRepositoryInterface;
use ValeApp\Domain\Content\Repository\PostRepositoryInterface;
use ValeApp\Domain\Seo\Repository\SeoMetaRepositoryInterface;
use ValeApp\Domain\Shared\Repository\SettingsRepositoryInterface;
use ValeApp\Domain\User\Repository\UserRepositoryInterface;

final class GenerateSitemapUseCase
{
    public function __construct(
        private readonly SeoMetaRepositoryInterface $seoMeta,
        private readonly SettingsRepositoryInterface $settings,
        private readonly PostRepositoryInterface $posts,
        private readonly UserRepositoryInterface $users,
        private readonly string $baseUrl,
        private readonly ?ContentTypeRepositoryInterface $contentTypes = null,
    ) {
    }

    /**
     * Build a complete XML sitemap string.
     */
    public function execute(): string
    {
        $siteUrl        = htmlspecialchars(rtrim($this->baseUrl, '/'), ENT_XML1, 'UTF-8');
        $blogPrefix     = '/' . ltrim($this->settings->get('routing_blog_prefix', '/blog'), '/');
        $shopPrefix     = '/' . ltrim($this->settings->get('routing_shop_prefix', '/shop'), '/');
        $pagePrefix     = trim((string) ($this->settings->get('routing_page_prefix', '') ?? ''), '/');
        $pagePrefix     = $pagePrefix !== '' ? '/' . $pagePrefix : '';
        $entries        = $this->seoMeta->findIndexableEntries();

        $blogEnabled  = ($this->settings->get('blog_enabled', '1') ?? '1')                 === '1';
        $pagesEnabled = ($this->settings->get('pages_enabled', '1') ?? '1')                === '1';
        $shopEnabled  = ($this->settings->get('shop_enabled', '1') ?? '1')                 === '1';
        $homepageId   = (int) $this->settings->get('homepage_page_id', '0');
        $cptEnabled   = ($this->settings->get('custom_content_types_enabled', '1') ?? '1') === '1';

        /** @var array<string, string> $cptPrefixes active custom content type slug => public base path */
        $cptPrefixes = [];
        if ($cptEnabled && $this->contentTypes !== null) {
            foreach ($this->contentTypes->findActiveCustom() as $type) {
                /** @var ContentType $type */
                $cptPrefixes[(string) $type->getSlug()] = $type->getPublicBasePath();
            }
        }

        $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        // Homepage
        $xml .= "  <url>\n";
        $xml .= "    <loc>{$siteUrl}/</loc>\n";
        $xml .= "    <changefreq>daily</changefreq>\n";
        $xml .= "    <priority>1.0</priority>\n";
        $xml .= "  </url>\n";

        foreach ($entries as $entry) {
            $slug    = htmlspecialchars($entry['slug'], ENT_XML1, 'UTF-8');
            $type    = $entry['entity_type'];
            $lastmod = $entry['updated_at'] ?? null;

            // Listed above as the site root already.
            if ($type === 'page' && $homepageId > 0 && (int) ($entry['entity_id'] ?? 0) === $homepageId) {
                continue;
            }

            // A disabled module must not advertise its URLs to search engines.
            $isEnabled = match ($type) {
                'post'    => $blogEnabled,
                'page'    => $pagesEnabled,
                'product' => $shopEnabled,
                default   => isset($cptPrefixes[$type]),
            };
            if (!$isEnabled) {
                continue;
            }

            // Build URL based on entity type
            $loc = match ($type) {
                'post'    => "{$siteUrl}{$blogPrefix}/{$slug}",
                'page'    => "{$siteUrl}{$pagePrefix}/{$slug}",
                'product' => "{$siteUrl}{$shopPrefix}/{$slug}",
                default   => "{$siteUrl}{$cptPrefixes[$type]}/{$slug}",
            };

            $xml .= "  <url>\n";
            $xml .= "    <loc>{$loc}</loc>\n";
            if ($lastmod !== null) {
                $xml .= "    <lastmod>" . date('Y-m-d', strtotime($lastmod)) . "</lastmod>\n";
            }
            $priority = $type === 'page' ? '0.8' : '0.6';
            $xml .= "    <priority>{$priority}</priority>\n";
            $xml .= "  </url>\n";
        }

        // Author pages carry the public bio, so they belong in the index too.
        if ($blogEnabled) {
            foreach ($this->posts->findPublishedAuthors() as $author) {
                $user = $this->users->findById($author['id']);
                if ($user === null || !$user->isActive()) {
                    continue;
                }

                $xml .= "  <url>\n";
                $xml .= "    <loc>{$siteUrl}{$blogPrefix}/author/{$author['id']}</loc>\n";
                if ($author['lastmod'] !== null) {
                    $xml .= '    <lastmod>' . date('Y-m-d', strtotime($author['lastmod'])) . "</lastmod>\n";
                }
                $xml .= "    <priority>0.5</priority>\n";
                $xml .= "  </url>\n";
            }
        }

        $xml .= "</urlset>\n";

        return $xml;
    }
}
