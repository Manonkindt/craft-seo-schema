<?php

namespace manonkindt\seoschema\models;

use craft\base\Model;

/**
 * Plugin settings (stored in project config).
 */
class Settings extends Model
{
    /**
     * Add the meta tags to `{{ head() }}` automatically.
     * Turn off to place `{{ craft.seoSchema.render() }}` yourself.
     */
    public bool $autoInject = true;

    /**
     * Send `noindex, nofollow` on every environment that is not `production`.
     */
    public bool $noindexOnNonProduction = true;

    /**
     * Size of the social sharing image (Facebook/LinkedIn recommend 1200×630).
     */
    public int $ogImageWidth = 1200;
    public int $ogImageHeight = 630;

    /** Output schema.org JSON-LD. */
    public bool $schemaEnabled = true;

    /** Add a BreadcrumbList to every page. */
    public bool $breadcrumbs = true;

    /**
     * schema.org mapping per entry type, keyed by entry type UID:
     * ['type' => 'JobPosting', 'values' => [['path' => 'title', 'template' => '{title}'], …]]
     * (a list of rows, because project config can’t have dots in keys).
     */
    public array $schemaMappings = [];

    // Redirects & 404s

    public bool $redirectsEnabled = true;

    /** Log URLs that give a 404. */
    public bool $logNotFound = true;

    /** Create a 301 when the URL of an entry (or category…) changes. */
    public bool $redirectOnUriChange = true;

    /** Pass ?utm_source=… etc. on to the destination. */
    public bool $redirectKeepQueryString = true;

    /** Paths that are never logged as 404 (one per line, * as wildcard). Bots probing for WordPress etc. */
    public string $notFoundIgnore = "/wp-*\n/.env*\n/.git*\n/xmlrpc*\n*.map\n/apple-touch-icon*\n/favicon.ico\n/cpresources/*";

    /** Remove 404s that weren't hit for this many days (0 = never). */
    public int $notFoundRetentionDays = 90;

    // Sitemap & robots.txt

    public bool $sitemapEnabled = true;

    /** Sections / category groups left out, as "section:{uid}" or "group:{uid}". */
    public array $sitemapExclude = [];

    /** URLs per sitemap file. */
    public int $sitemapPageSize = 1000;

    /** Add the sharing image of each page (image sitemap). */
    public bool $sitemapImages = false;

    public bool $robotsEnabled = true;

    /** robots.txt on production (Twig). Empty = default. */
    public ?string $robotsTxt = null;

    /** robots.txt on other environments (Twig). Empty = default (block everything). */
    public ?string $robotsTxtNonProduction = null;

    // llms.txt & IndexNow

    /** Serve /llms.txt: a short, readable overview of the site for AI assistants. */
    public bool $llmsEnabled = false;

    /** Extra text under the site description in llms.txt (Markdown). */
    public ?string $llmsIntro = null;

    /** Tell IndexNow (Bing, Yandex, Seznam…) about changed pages, on production only. */
    public bool $indexNowEnabled = false;

    /** IndexNow key, also served at /{key}.txt. Generated when IndexNow is turned on. */
    public ?string $indexNowKey = null;

    public function getRobotsTxt(): string
    {
        return $this->robotsTxt ?: \manonkindt\seoschema\services\Sitemap::defaultRobots();
    }

    public function getRobotsTxtNonProduction(): string
    {
        return $this->robotsTxtNonProduction ?: \manonkindt\seoschema\services\Sitemap::defaultRobotsNonProduction();
    }

    protected function defineRules(): array
    {
        return [
            [['autoInject', 'noindexOnNonProduction', 'schemaEnabled', 'breadcrumbs', 'redirectsEnabled', 'logNotFound', 'redirectOnUriChange', 'redirectKeepQueryString', 'sitemapEnabled', 'sitemapImages', 'robotsEnabled', 'llmsEnabled', 'indexNowEnabled'], 'boolean'],
            [['llmsIntro'], 'string'],
            [['indexNowKey'], 'match', 'pattern' => '/^[a-zA-Z0-9\\-]{8,128}$/'],
            [['sitemapPageSize'], 'integer', 'min' => 100, 'max' => 50000],
            [['robotsTxt', 'robotsTxtNonProduction'], 'string'],
            [['notFoundIgnore'], 'string'],
            [['notFoundRetentionDays'], 'integer', 'min' => 0],
            [['ogImageWidth', 'ogImageHeight'], 'integer', 'min' => 200, 'max' => 4000],
        ];
    }
}
