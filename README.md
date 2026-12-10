# SEO & Schema.org

SEO voor Craft CMS 5: meta- en socialvelden met live preview, schema.org, redirects, 404-log, sitemaps, robots.txt en een SEO-audit met crawler.

## Status

**Fase 1 (klaar):**
- Veldtype **SEO** met drie tabs: zoekmachines, social media en geavanceerd
- Live preview van Google, Facebook/LinkedIn en X, plus lengtemeters (tekens en pixels)
- Fallbacks: de paginatitel, instelbare tekst- en assetvelden, en de standaardwaarden per site
- **SEO → Standaardwaarden** per site: sitenaam, titelpatroon, titel van de homepage, standaardbeschrijving en -afbeelding, X-handle
- Automatische output in `{{ head() }}`: title, description, robots, canonical, hreflang, Open Graph en Twitter
- `noindex` op elke omgeving die niet `production` is (staat standaard aan)

**Fase 2 (klaar): schema.org**
- **SEO → Schema.org** (enkel admins): kies per entry type een type en koppel elke eigenschap aan een veld of Twig. Een losse handle zoals `{heroImage}` of `{postDate}` koppelt het veld rechtstreeks.
- Types: Article, BlogPosting, NewsArticle, JobPosting, Recipe, Event, FAQPage en Product, met de verplichte en aanbevolen velden volgens Google.
- In het SEO-veld komt een extra tab (bv. "Vacature") waar redacteurs elke eigenschap kunnen overschrijven, met live JSON-LD, een melding over ontbrekende verplichte info en een link naar de Google-test.
- Op elke pagina: Organization of LocalBusiness (in te stellen bij Standaardwaarden), WebSite, WebPage en BreadcrumbList.
- Koppelingen zitten in project config, dus ze gaan mee met een deploy.

**Fase 3 (klaar): redirects en 404's**
- **SEO → Redirects**: exacte URL's, wildcards (`/nieuws/*` → `/blog/$1`) en regex; 301, 302, 307 of 410. Je verwijst door naar een URL of naar een entry (blijft werken als haar URL later verandert). Je kan zoeken en sorteren, en CSV importeren en exporteren.
- Redirects gelden enkel voor URL's die anders een 404 geven, dus ze verbergen nooit een bestaande pagina.
- **Automatisch:** verandert de slug of bovenliggende pagina van een entry, dan komt er een 301 van de oude URL naar de entry, zonder ketens.
- **SEO → 404's**: per URL de hits, de laatste hit en waar de bezoeker vandaan kwam. Met één klik maak je een redirect (de 404 verdwijnt dan uit de lijst). Bots kan je verbergen, en trackingparameters worden genegeerd.
- Oude 404's worden opgeruimd na 90 dagen (instelbaar). Paden zoals `/wp-*` worden nooit gelogd.

**Fase 4 (klaar): sitemap en robots.txt**
- `/sitemap.xml` per site: een index met per sectie (en categoriegroep) een eigen sitemap, opgesplitst in bestanden van 1000 URL's (instelbaar).
- Enkel live entries met een URL. Pagina's met noindex of met een canonieke URL naar een andere pagina vallen er automatisch uit.
- Bij meertalige sites staan de hreflang-alternatieven erin, plus `x-default`. Optioneel ook de deelafbeelding per pagina (image sitemap).
- Gecachet tot er een entry in verandert.
- `/robots.txt` met een aparte tekst voor productie en voor andere omgevingen (standaard: alles blokkeren). Twig mag, en de sitemap-URL's komen er vanzelf in.
- **SEO → Sitemap & robots.txt** (enkel admins): secties aan- en uitzetten, robots.txt bewerken, en zien wat zoekmachines nu krijgen.
- Staat er een `robots.txt` of `sitemap.xml` als bestand in `web/`, dan toont de webserver dat bestand. Het CP waarschuwt daarvoor.

**Fase 5 (klaar): import, audit en extra's**
- **Import vanuit SEO Fields** (SEO → Importeren, of `php craft seo-schema/import/seo-fields`):
  1. Zet de SEO Fields-velden om naar dit veld. De waarden blijven bewaard (titel, beschrijving, Facebook/X, noindex, canonical, "sitenaam verbergen").
  2. Neemt de standaardwaarden, sitemap-instellingen, schema-koppelingen, eigen robots.txt, redirects en openstaande 404's over. Regex-redirects worden omgezet, dubbels overgeslagen. Absolute bestemmingen op de eigen domeinen (ook staging, als je dat aanvinkt) worden paden.
  - Er wordt niets verwijderd: SEO Fields kan je daarna zelf verwijderen.
- **SEO → SEO-audit**, in de stijl van Ahrefs:
  - **Gezondheidsscore**: het aandeel pagina's zonder fouten.
  - Aantal problemen per niveau (fouten, waarschuwingen, opmerkingen) en een lijst **Belangrijkste problemen** met het aantal pagina's en een knop **Bekijk**.
  - Problemen die voor de hele site gelden (geen HTTPS, geen Organization-schema op de homepage, sitemap uit).
  - Twee bronnen:
    - **De SEO-velden** (altijd actueel): geen of te lange/korte titel of beschrijving, dubbels, standaardbeschrijving, geen deelafbeelding, onvolledige schema.org…
    - **Een crawl** van de echte pagina's (knop **Nu crawlen**, loopt via de wachtrij met voortgangsbalk): kapotte links, links naar redirects, pagina's die doorverwijzen of een fout geven, `lang`-attribuut, title- en H1-tags, onvolledige Open Graph, X-card, ontbrekende canonical, afbeeldingen zonder alt, HTTP-inhoud op HTTPS, ongeldige JSON-LD, pagina's zonder inkomende interne links en indexeerbare pagina's die niet in de sitemap staan.
  - Wekelijks crawlen via cron: `php craft seo-schema/audit/crawl` (of `--site=handle`).
  - Grenzen: tot 500 pagina's per crawl en 300 extra gelinkte URL's. De server haalt de pagina's zelf op, dus een site achter een wachtwoord of firewall kan niet gecrawld worden.
- **llms.txt**: een Markdown-overzicht van de site voor AI-assistenten, op basis van de secties in de sitemap (in te schakelen bij Sitemap & robots.txt).
- **IndexNow**: meldt nieuwe en gewijzigde pagina's meteen aan Bing, Yandex en co. Enkel op productie; de sleutel en het sleutelbestand regelt de plugin.
- **Siteverificatie** bij Standaardwaarden: Google, Bing, Pinterest en Facebook. Je mag de hele metatag plakken; ze komen enkel op de homepage.
- In het SEO-veld: **Enkel deze titel tonen**, zonder het titelpatroon met sitenaam.

## Gebruik in templates

De tags komen automatisch in `{{ head() }}`. Verwijder dan je eigen `<title>` uit de layout.

```twig
{# Waarden overschrijven voor deze pagina (bv. zoekpagina, eigen route) #}
{% do craft.seoSchema.set({ title: 'Zoekresultaten', noindex: true }) %}

{# Een ander element gebruiken #}
{% do craft.seoSchema.setElement(product) %}

{# Zelf plaatsen (zet dan "Metatags automatisch toevoegen" uit) #}
{{ craft.seoSchema.render() }}

{# Schema: uitzetten op deze pagina, eigenschappen overschrijven of een node toevoegen #}
{% do craft.seoSchema.set({ schema: false }) %}
{% do craft.seoSchema.set({ schema: { 'offers.price': product.price } }) %}
{% do craft.seoSchema.addSchema({ '@type': 'Service', name: 'Webdesign' }) %}

{# Losse waarden #}
{% set tags = craft.seoSchema.tags(entry) %}
{{ entry.seo.getFullTitle() }}
```

## Lokaal ontwikkelen

In `sandbox/` staat een Craft-testsite in DDEV (zit niet in git):

```bash
cd sandbox && ddev start
```

- Site: https://seo-schema-sandbox.ddev.site
- CP-login: zie `sandbox/CREDENTIALS.local.txt`, of maak een loginlink met `ddev craft users/impersonate admin`
- Testinhoud: `blog/`, `jobs/backend-developer` (JobPosting) en `recepten/chocomousse` (Recipe)
- Na het toevoegen van een nieuw template: `ddev craft clear-caches/compiled-templates` als je oude output blijft zien (mutagen behoudt soms de oude bestandstijd)
- De plugin is via een Composer path-repository gelinkt (`/var/www/plugin`), dus wijzigingen in `src/` zijn meteen zichtbaar.
- SEO Fields staat ook in de testsite, om de import te testen.
- Een crawl test je met `ddev craft seo-schema/audit/crawl`. De basis-URL van elke site moet een volledige URL zijn (bv. `$PRIMARY_SITE_URL/en`), anders weet de console niet waar de site staat.

### Goed om te weten
- `Plugins::savePluginSettings()` van Craft schrijft enkel de meegegeven instellingen naar project config. Daarom overschrijft `Plugin::afterSaveSettings()` dat en schrijft altijd alle instellingen weg, zodat een scherm dat maar een deel bewaart de rest niet wist.
