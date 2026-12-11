# SEO & Schema.org for Craft CMS

Everything a Craft CMS 5 site needs for search engines, in one plugin: meta and social fields with live previews, schema.org structured data, redirects, a 404 log, XML sitemaps, robots.txt and an SEO audit that crawls your site.

## Requirements

- Craft CMS 5.6 or later
- PHP 8.2 or later

## Installation

Install it from the Plugin Store in the control panel, or with Composer:

```bash
composer require manonkindt/craft-seo-schema
php craft plugin/install seo-schema
```

Then add an **SEO** field to your entry types and remove your own `<title>` tag from your layout: the plugin outputs it for you.

## Features

### SEO field with live previews
- Meta title and description, with length meters in characters and pixels.
- Open Graph and X (Twitter) title, description and image.
- Live previews of Google, Facebook/LinkedIn and X while you type.
- Noindex, nofollow and a custom canonical URL per page.
- Smart fallbacks: the entry title, the text and image fields you choose per field, and the site defaults.
- “Show this title only” to skip the title pattern on a single page.

### Site defaults
- Per site: site name, title pattern (`{title} | {siteName}`), homepage title, fallback description and sharing image, X handle.
- Your organization or local business (type, logo, address, social profiles, opening hours) for schema.org.
- Site verification tags for Google, Bing, Pinterest and Facebook. Paste the whole meta tag; only the code is kept.

### Schema.org
- Choose a type per entry type and map each property to a field or a Twig template: Article, BlogPosting, NewsArticle, JobPosting, Recipe, Event, FAQPage and Product, with the properties Google requires and recommends.
- Editors get an extra tab in the SEO field to override any property, with live JSON-LD and a warning when something Google requires is missing.
- On every page: Organization or LocalBusiness, WebSite, WebPage and BreadcrumbList, linked to each other.
- Mappings live in project config, so they deploy with the rest of your site.

### Redirects and 404s
- Exact, wildcard (`/news/*` → `/blog/$1`) and regex redirects; 301, 302, 307 or 410.
- Redirect to a URL or to an entry, so it keeps working when the entry's URL changes.
- Automatic 301s when an entry's slug or parent changes, without redirect chains.
- Redirects only apply to URLs that would otherwise be a 404, so they never hide an existing page.
- CSV import and export, search, sorting and hit counts.
- A 404 log with hits, last hit and referrer. Turn a 404 into a redirect in one click. Tracking parameters are ignored, bot paths like `/wp-*` are never logged, and old 404s are cleaned up after 90 days (configurable).

### Sitemaps, robots.txt and llms.txt
- `/sitemap.xml` per site: an index with a sitemap per section and category group, split into files of 1,000 URLs.
- Only live pages with a URL. Pages with noindex, or with a canonical URL pointing elsewhere, are left out automatically.
- hreflang alternates for multi-site, optional image sitemap, and caching that refreshes when content changes.
- `/robots.txt` with separate rules for production and for other environments (blocked by default, so staging never ends up in Google). Twig is allowed, and your sitemap URLs are added for you.
- Optional `/llms.txt`: a Markdown overview of your site for AI assistants.
- Optional IndexNow: new and changed pages are submitted to Bing and other search engines right away (production only).

### SEO audit
- A **health score** (the share of pages without errors), issues per level (errors, warnings, notices) and a list of **top issues**, each with the pages it affects.
- Checks from the SEO fields, always up to date: missing, short or long titles and descriptions, duplicates, the default description, missing sharing images, incomplete schema.org.
- Checks from a **crawl** of the real pages, run from the control panel (in the queue, with progress) or from cron: broken links, links to redirects, pages that redirect or error, missing `lang`, title and H1 tags, incomplete Open Graph, missing X card or canonical, images without alt text, HTTP content on HTTPS pages, invalid JSON-LD, pages without incoming internal links and indexable pages missing from the sitemap.
- Site-wide checks: HTTPS, an Organization schema on the homepage, the sitemap.
- A crawl covers up to 500 pages. Your server fetches the pages itself, so sites behind a password or firewall can't be crawled.

### Moving from SEO Fields
If SEO Fields is installed, **SEO → Import** switches its fields to this plugin's field and keeps their values, then copies the defaults, sitemap settings, schema mappings, custom robots.txt, redirects (regex redirects are converted) and open 404s. Nothing is deleted. The same is available as `php craft seo-schema/import/seo-fields`.

## Output

Tags are added to `{{ head() }}` automatically: title, description, robots, canonical, hreflang, Open Graph, X card and JSON-LD. Outside the `production` environment every page gets `noindex, nofollow` (you can turn this off).

To change things from a template:

```twig
{# Override values for this page, e.g. a search page or a custom route #}
{% do craft.seoSchema.set({ title: 'Search results', noindex: true }) %}

{# Use another element as the source #}
{% do craft.seoSchema.setElement(product) %}

{# Place the tags yourself (turn off “Add meta tags automatically” first) #}
{{ craft.seoSchema.render() }}

{# Schema.org: turn it off on this page, override properties or add a node #}
{% do craft.seoSchema.set({ schema: false }) %}
{% do craft.seoSchema.set({ schema: { 'offers.price': product.price } }) %}
{% do craft.seoSchema.addSchema({ '@type': 'Service', name: 'Web design' }) %}

{# Get the values #}
{% set tags = craft.seoSchema.tags(entry) %}
{{ entry.seo.getFullTitle() }}
```

## Console commands

```bash
# Crawl all sites (or one with --site=handle) and print the health score; run it weekly from cron
php craft seo-schema/audit/crawl

# Import from SEO Fields
php craft seo-schema/import/seo-fields
```

## Configuration

Most settings are in the control panel. You can also set them per environment in `config/seo-schema.php`, for example:

```php
<?php

return [
    'noindexOnNonProduction' => true,
    'notFoundRetentionDays' => 60,
    'sitemapPageSize' => 500,
];
```

## Permissions

Besides access to the plugin, you can give users permission to edit the SEO defaults, manage redirects, view and manage 404s, and view the SEO audit. Schema.org mappings, sitemap and robots.txt settings are for admins.

## Support

Questions or problems? Open an issue on [GitHub](https://github.com/Manonkindt/craft-seo-schema/issues) or email [hello@studiopointblack.be](mailto:hello@studiopointblack.be).

Made by [Studio Point Black](https://studiopointblack.be).
