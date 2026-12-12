# Release Notes for SEO & Schema.org

## 1.0.2 - 2026-12-12
- New icon for the SEO item in the control panel menu.

## 1.0.1 - 2026-12-12
- New plugin icon, and an icon for the SEO item in the control panel menu.
- The homepage now shares its homepage title (or the site name) as social title, instead of the entry title.
- Wildcard redirects are labelled "wildcard" in the redirect list.

## 1.0.0 - 2026-12-11
- Initial release.
- SEO field with meta, social and advanced tabs, live Google, Facebook/LinkedIn and X previews, and length meters.
- Site defaults: title pattern, homepage title, fallback description and image, X handle, organization or local business, site verification tags.
- Automatic output in `{{ head() }}`: title, description, robots, canonical, hreflang, Open Graph, X card and JSON-LD; noindex outside production.
- Schema.org mappings per entry type (Article, BlogPosting, NewsArticle, JobPosting, Recipe, Event, FAQPage, Product), editor overrides with live JSON-LD, plus Organization, WebSite, WebPage and BreadcrumbList on every page.
- Redirects (exact, wildcard, regex; 301, 302, 307, 410; to a URL or an entry), automatic redirects when URIs change, CSV import and export.
- 404 log with hits, referrers and one-click redirects.
- XML sitemaps per site and section with hreflang, optional images and caching; robots.txt per environment; optional llms.txt and IndexNow.
- SEO audit with a health score, top issues and a site crawler, from the control panel or `php craft seo-schema/audit/crawl`.
- Import from SEO Fields.
