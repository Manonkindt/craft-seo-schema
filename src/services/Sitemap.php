<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Category;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use manonkindt\seoschema\Plugin;
use yii\base\Component;

/**
 * XML sitemaps: one index per site, one (paginated) sitemap per section or
 * category group. Pages with noindex, or with a canonical URL elsewhere,
 * are left out. Output is cached until an element in it changes.
 */
class Sitemap extends Component
{
    public const TYPE_SECTION = 'section';
    public const TYPE_GROUP = 'group';

    // Sources
    // -------------------------------------------------------------------------

    /**
     * All sections and category groups that have URLs on a site.
     *
     * @return array<int, array{type: string, handle: string, uid: string, name: string, included: bool, elementType: class-string<ElementInterface>, criteria: array}>
     */
    public function getSources(?int $siteId = null): array
    {
        $excluded = Plugin::getInstance()->getSettings()->sitemapExclude;
        $sources = [];

        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            $settings = $section->getSiteSettings();
            if (!$this->hasUrls($settings, $siteId)) {
                continue;
            }
            $sources[] = [
                'type' => self::TYPE_SECTION,
                'handle' => $section->handle,
                'uid' => $section->uid,
                'name' => Craft::t('site', $section->name),
                'kind' => $section->type,
                'included' => !in_array(self::TYPE_SECTION . ':' . $section->uid, $excluded, true),
                'elementType' => Entry::class,
                'criteria' => ['sectionId' => $section->id],
            ];
        }

        foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
            if (!$this->hasUrls($group->getSiteSettings(), $siteId)) {
                continue;
            }
            $sources[] = [
                'type' => self::TYPE_GROUP,
                'handle' => $group->handle,
                'uid' => $group->uid,
                'name' => Craft::t('site', $group->name),
                'kind' => 'category',
                'included' => !in_array(self::TYPE_GROUP . ':' . $group->uid, $excluded, true),
                'elementType' => Category::class,
                'criteria' => ['groupId' => $group->id],
            ];
        }

        return $sources;
    }

    private function hasUrls(array $siteSettings, ?int $siteId): bool
    {
        foreach ($siteSettings as $settings) {
            if (($siteId === null || $settings->siteId === $siteId) && $settings->hasUrls) {
                return true;
            }
        }
        return false;
    }

    public function getSource(string $type, string $handle, int $siteId): ?array
    {
        foreach ($this->getSources($siteId) as $source) {
            if ($source['type'] === $type && $source['handle'] === $handle && $source['included']) {
                return $source;
            }
        }
        return null;
    }

    private function query(array $source, Site $site): ElementQuery
    {
        /** @var ElementQuery $query */
        $query = $source['elementType']::find();
        Craft::configure($query, $source['criteria']);
        return $query->siteId($site->id)->status('live')->uri(':notempty:');
    }

    // URLs
    // -------------------------------------------------------------------------

    public function getIndexUrl(Site $site): string
    {
        return UrlHelper::siteUrl('sitemap.xml', null, null, $site->id);
    }

    public function getPageUrl(Site $site, array $source, int $page): string
    {
        return UrlHelper::siteUrl("sitemaps/{$source['type']}-{$source['handle']}-{$page}.xml", null, null, $site->id);
    }

    /**
     * Sitemap index URLs of every site on the given host (for robots.txt).
     *
     * @return string[]
     */
    public function getIndexUrlsForHost(string $host): array
    {
        $urls = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteHost = parse_url((string)$site->getBaseUrl(), PHP_URL_HOST);
            if ($site->hasUrls && $siteHost === $host) {
                $urls[] = $this->getIndexUrl($site);
            }
        }
        return array_values(array_unique($urls));
    }

    // XML
    // -------------------------------------------------------------------------

    public function renderIndex(Site $site): string
    {
        return $this->cached("index:{$site->id}", function() use ($site) {
            $pageSize = $this->pageSize();
            $items = [];
            foreach ($this->getSources($site->id) as $source) {
                if (!$source['included']) {
                    continue;
                }
                $query = $this->query($source, $site);
                $count = (int)(clone $query)->count();
                if (!$count) {
                    continue;
                }
                $lastmod = (clone $query)->orderBy(['elements.dateUpdated' => SORT_DESC])->one()?->dateUpdated;
                for ($page = 1; $page <= (int)ceil($count / $pageSize); $page++) {
                    $items[] = [$this->getPageUrl($site, $source, $page), $lastmod];
                }
            }

            $xml = $this->header() . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
            foreach ($items as [$loc, $lastmod]) {
                $xml .= "  <sitemap>\n    <loc>" . $this->e($loc) . "</loc>\n";
                if ($lastmod instanceof DateTime) {
                    $xml .= '    <lastmod>' . $lastmod->format(DATE_W3C) . "</lastmod>\n";
                }
                $xml .= "  </sitemap>\n";
            }
            return $xml . "</sitemapindex>\n";
        });
    }

    public function renderPage(Site $site, array $source, int $page): ?string
    {
        $pageSize = $this->pageSize();

        return $this->cached("page:{$site->id}:{$source['type']}:{$source['handle']}:{$page}", function() use ($site, $source, $page, $pageSize) {
            $elements = $this->query($source, $site)
                ->orderBy(['elements.id' => SORT_ASC])
                ->offset(($page - 1) * $pageSize)
                ->limit($pageSize)
                ->all();
            if (!$elements && $page > 1) {
                return null;
            }

            $alternates = $this->alternates($source, $elements);
            $withImages = Plugin::getInstance()->getSettings()->sitemapImages;
            $meta = Plugin::getInstance()->meta;

            $xml = $this->header()
                . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
                . ' xmlns:xhtml="http://www.w3.org/1999/xhtml"'
                . ($withImages ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '')
                . ">\n";

            foreach ($elements as $element) {
                $url = $element->getUrl();
                $data = $meta->getData($element);
                if (!$url || $data->noindex || ($data->canonical && rtrim($data->canonical, '/') !== rtrim($url, '/'))) {
                    continue;
                }

                $xml .= "  <url>\n    <loc>" . $this->e($url) . "</loc>\n";
                if ($element->dateUpdated) {
                    $xml .= '    <lastmod>' . $element->dateUpdated->format(DATE_W3C) . "</lastmod>\n";
                }
                foreach ($alternates[$element->id] ?? [] as [$lang, $href]) {
                    $xml .= '    <xhtml:link rel="alternate" hreflang="' . $this->e($lang) . '" href="' . $this->e($href) . "\"/>\n";
                }
                if ($withImages && ($image = $data->getOgImage())) {
                    $src = $image->getUrl(null, true);
                    if ($src) {
                        $xml .= "    <image:image>\n      <image:loc>" . $this->e($src) . "</image:loc>\n    </image:image>\n";
                    }
                }
                $xml .= "  </url>\n";
            }

            return $xml . "</urlset>\n";
        });
    }

    /**
     * hreflang links for elements that exist in more than one site.
     *
     * @param ElementInterface[] $elements
     * @return array<int, array<int, array{0: string, 1: string}>>
     */
    private function alternates(array $source, array $elements): array
    {
        if (!$elements || !Craft::$app->getIsMultiSite()) {
            return [];
        }

        /** @var ElementQuery $query */
        $query = $source['elementType']::find();
        Craft::configure($query, $source['criteria']);
        $versions = $query
            ->id(array_map(fn($e) => $e->id, $elements))
            ->siteId('*')
            ->status('live')
            ->unique(false)
            ->all();

        $byId = [];
        foreach ($versions as $version) {
            $url = $version->getUrl();
            if ($url) {
                $byId[$version->id][$version->siteId] = [$version->getSite()->language, $url];
            }
        }

        $primary = Craft::$app->getSites()->getPrimarySite()->id;
        $result = [];
        foreach ($byId as $id => $links) {
            if (count($links) < 2) {
                continue;
            }
            $result[$id] = array_values($links);
            if (isset($links[$primary])) {
                $result[$id][] = ['x-default', $links[$primary][1]];
            }
        }
        return $result;
    }

    // Helpers
    // -------------------------------------------------------------------------

    private function pageSize(): int
    {
        return max(100, min(50000, Plugin::getInstance()->getSettings()->sitemapPageSize));
    }

    private function header(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Caches until an element used in the output changes (Craft's element cache tags).
     */
    private function cached(string $key, callable $build): ?string
    {
        $cache = Craft::$app->getCache();
        $key = 'seo-schema:sitemap:' . $key;
        $hit = $cache->get($key);
        if ($hit !== false) {
            return $hit;
        }

        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        try {
            $xml = $build();
        } finally {
            [$dependency, $duration] = $elements->stopCollectingCacheInfo();
        }

        if ($xml !== null) {
            $dependency ??= new \yii\caching\TagDependency(['tags' => []]);
            $dependency->tags[] = 'seo-schema:sitemap';
            $cache->set($key, $xml, $duration ?? 86400, $dependency);
        }
        return $xml;
    }

    public function invalidate(): void
    {
        \yii\caching\TagDependency::invalidate(Craft::$app->getCache(), 'seo-schema:sitemap');
    }

    // llms.txt
    // -------------------------------------------------------------------------

    /** Pages per section in llms.txt: it's a summary, not a full index. */
    public const LLMS_PER_SECTION = 100;

    public function renderLlms(Site $site): string
    {
        return $this->cached("llms:{$site->id}", function() use ($site) {
            $plugin = Plugin::getInstance();
            $settings = $plugin->getSettings();
            $defaults = $plugin->defaults->getForSite($site->id);
            $meta = $plugin->meta;

            $out = '# ' . $this->md($defaults->getSiteName()) . "\n\n";
            if ($defaults->description) {
                $out .= '> ' . $this->md(preg_replace('/\s+/', ' ', $defaults->description)) . "\n\n";
            }
            if (trim((string)$settings->llmsIntro) !== '') {
                $out .= trim(str_replace("\r", '', $settings->llmsIntro)) . "\n\n";
            }

            foreach ($this->getSources($site->id) as $source) {
                if (!$source['included']) {
                    continue;
                }
                $lines = [];
                foreach ($this->query($source, $site)->limit(self::LLMS_PER_SECTION)->all() as $element) {
                    $url = $element->getUrl();
                    $data = $meta->getData($element);
                    if (!$url || $data->noindex || ($data->canonical && rtrim($data->canonical, '/') !== rtrim($url, '/'))) {
                        continue;
                    }
                    $line = '- [' . $this->md($data->getTitle()) . '](' . $url . ')';
                    $description = trim(preg_replace('/\s+/', ' ', (string)$data->getDescription()));
                    if ($description !== '' && $description !== trim((string)$defaults->description)) {
                        $line .= ': ' . $this->md($description);
                    }
                    $lines[] = $line;
                }
                if ($lines) {
                    $out .= '## ' . $this->md($source['name']) . "\n\n" . implode("\n", $lines) . "\n\n";
                }
            }

            if ($settings->sitemapEnabled) {
                $out .= "## Optional\n\n- [XML sitemap](" . $this->getIndexUrl($site) . "): every page of this site\n";
            }

            return rtrim($out) . "\n";
        });
    }

    /** Keeps Markdown link syntax intact. */
    private function md(string $text): string
    {
        return str_replace(['[', ']', "\n"], ['(', ')', ' '], trim($text));
    }

    // robots.txt
    // -------------------------------------------------------------------------

    public static function defaultRobots(): string
    {
        return <<<TXT
User-agent: *
Disallow: /{{ cpTrigger }}/
Disallow: /cpresources/
Disallow: /vendor/
Disallow: /.env

{% for url in sitemapUrls %}
Sitemap: {{ url }}
{% endfor %}
TXT;
    }

    public static function defaultRobotsNonProduction(): string
    {
        return <<<TXT
# {{ environment }}: keep search engines out
User-agent: *
Disallow: /
TXT;
    }

    public function renderRobots(Site $site, ?string $host = null): string
    {
        $settings = Plugin::getInstance()->getSettings();
        $isProduction = Craft::$app->env === 'production';
        $template = $isProduction || !$settings->noindexOnNonProduction ? $settings->getRobotsTxt() : $settings->getRobotsTxtNonProduction();
        $host ??= (string)parse_url((string)$site->getBaseUrl(), PHP_URL_HOST);

        $output = Craft::$app->getView()->renderString($template, [
            'sitemapUrls' => $settings->sitemapEnabled ? $this->getIndexUrlsForHost($host) : [],
            'siteUrl' => $site->getBaseUrl(),
            'cpTrigger' => Craft::$app->getConfig()->getGeneral()->cpTrigger ?? 'admin',
            'environment' => Craft::$app->env,
            'isProduction' => $isProduction,
        ]);

        // Tidy up blank lines left by Twig tags
        $output = preg_replace("/\n{3,}/", "\n\n", str_replace("\r", '', $output));
        return trim($output) . "\n";
    }
}
