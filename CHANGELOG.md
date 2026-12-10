# Changelog

## 1.0.0 - Unreleased
- SEO field with meta, social and advanced tabs and live Google, Facebook/LinkedIn and X previews
- Site defaults (title pattern, homepage title, fallback description and image, X handle)
- Automatic meta tag output, hreflang alternates, noindex outside production
- schema.org: per entry type mappings (Article, JobPosting, Recipe, Event, FAQPage, Product), editor overrides with live JSON-LD preview, site organization / local business, WebSite, WebPage and breadcrumbs
- Redirects (exact, wildcard, regex; 301/302/307/410; to a URL or an entry), automatic redirects on URI changes, CSV import/export
- 404 log with hits, referrer, hide/delete and one-click redirects
- XML sitemaps per site and section, with hreflang, optional images, noindex/canonical exclusion and caching
- robots.txt per environment, editable with Twig
- Import from SEO Fields: field values, defaults, sitemap settings, schema mappings, robots.txt, redirects (regex converted) and open 404s, from the CP or the console
- SEO audit: health score, issues per level, top issues and filtered page lists, based on the SEO fields and a site crawl (broken links, redirects, lang, title/H1, Open Graph, X card, canonical, alt text, mixed content, JSON-LD, orphan pages, pages missing from the sitemap)
- Crawls run in the queue with progress, or with `php craft seo-schema/audit/crawl` from cron
- llms.txt, IndexNow on production, site verification meta tags
- "Show this title only" option in the SEO field
