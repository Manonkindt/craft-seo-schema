<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\elements\db\ElementQuery;
use craft\models\Site;
use manonkindt\seoschema\Plugin;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * Checks every page with a URL for common SEO problems, using the same
 * values the plugin outputs (so fallbacks and defaults count).
 */
class Audit extends Component
{
    public const ERROR = 'error';
    public const WARNING = 'warning';
    public const NOTICE = 'notice';
    public const INFO = 'info';

    public const TITLE_MAX = 60;
    public const TITLE_MIN = 25;
    public const DESCRIPTION_MAX = 160;
    public const DESCRIPTION_MIN = 70;

    /** Pages checked per site, to keep the screen fast on very large sites. */
    public const LIMIT = 5000;

    private const CACHE_TAG = 'seo-schema:audit';

    /**
     * Issue types: severity and label.
     */
    public static function issueTypes(): array
    {
        $t = fn(string $s, array $p = []) => Craft::t('seo-schema', $s, $p);
        return [
            // Errors
            'pageBroken' => [self::ERROR, $t('Page returns an error (4XX/5XX)')],
            'crawlFailed' => [self::ERROR, $t('Page could not be fetched')],
            'brokenLinks' => [self::ERROR, $t('Links to a broken page')],
            'noDescription' => [self::ERROR, $t('No meta description')],
            'titleTagMissing' => [self::ERROR, $t('Title tag missing in the HTML')],
            'descriptionTagMissing' => [self::ERROR, $t('Meta description missing in the HTML')],
            'jsonLdInvalid' => [self::ERROR, $t('Structured data is invalid JSON')],
            'schemaMissing' => [self::ERROR, $t('Schema.org incomplete')],
            // Warnings
            'pageRedirects' => [self::WARNING, $t('3XX redirect')],
            'linksToRedirect' => [self::WARNING, $t('Links to a redirect')],
            'langMissing' => [self::WARNING, $t('HTML lang attribute missing')],
            'ogIncomplete' => [self::WARNING, $t('Open Graph tags incomplete')],
            'mixedContent' => [self::WARNING, $t('HTTP content on an HTTPS page')],
            'titleTagMultiple' => [self::WARNING, $t('More than one title tag')],
            'h1Missing' => [self::WARNING, $t('H1 missing')],
            'titleLong' => [self::WARNING, $t('Title too long')],
            'descriptionLong' => [self::WARNING, $t('Meta description too long')],
            'duplicateTitle' => [self::WARNING, $t('Same title as another page')],
            'duplicateDescription' => [self::WARNING, $t('Same description as another page')],
            'defaultDescription' => [self::WARNING, $t('Uses the default description')],
            // Notices
            'noIncomingLinks' => [self::NOTICE, $t('No incoming internal links')],
            'notInSitemap' => [self::NOTICE, $t('Indexable page not in sitemap')],
            'twitterCardMissing' => [self::NOTICE, $t('X (Twitter) card missing')],
            'canonicalMissing' => [self::NOTICE, $t('Canonical URL missing')],
            'structuredDataMissing' => [self::NOTICE, $t('No structured data')],
            'h1Multiple' => [self::NOTICE, $t('More than one H1')],
            'imagesNoAlt' => [self::NOTICE, $t('Images without alt text')],
            'titleShort' => [self::NOTICE, $t('Title short')],
            'descriptionShort' => [self::NOTICE, $t('Meta description short')],
            'noImage' => [self::NOTICE, $t('No sharing image')],
            'imageNoAlt' => [self::NOTICE, $t('Sharing image without alt text')],
            // Info
            'noindex' => [self::INFO, $t('Hidden from search engines')],
            'canonicalElsewhere' => [self::INFO, $t('Canonical URL points to another page')],
        ];
    }

    /**
     * Issues for the whole site rather than one page.
     */
    public static function siteIssueTypes(): array
    {
        $t = fn(string $s) => Craft::t('seo-schema', $s);
        return [
            'httpsMissing' => [self::WARNING, $t('The site doesn’t use HTTPS')],
            'organizationMissing' => [self::NOTICE, $t('Organization schema missing on the homepage')],
            'sitemapOff' => [self::NOTICE, $t('The XML sitemap is turned off')],
        ];
    }

    /**
     * @return array{pages: array, counts: array, checked: int, limited: bool, score: int, generated: int}
     */
    public function run(Site $site, bool $fresh = false): array
    {
        $cache = Craft::$app->getCache();
        $key = 'seo-schema:audit:' . $site->id;
        if ($fresh) {
            $cache->delete($key);
        }
        $hit = $cache->get($key);
        if ($hit !== false) {
            return $hit;
        }

        $elements = Craft::$app->getElements();
        $elements->startCollectingCacheInfo();
        try {
            $result = $this->check($site);
        } finally {
            [$dependency, $duration] = $elements->stopCollectingCacheInfo();
        }

        $dependency ??= new TagDependency(['tags' => []]);
        $dependency->tags[] = self::CACHE_TAG;
        $cache->set($key, $result, $duration ?? 86400, $dependency);

        return $result;
    }

    public function invalidate(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
    }

    private function check(Site $site): array
    {
        $plugin = Plugin::getInstance();
        $meta = $plugin->meta;
        $schema = $plugin->schema;

        $pages = [];
        $titles = [];
        $descriptions = [];
        $checked = 0;
        $limited = false;

        foreach ($plugin->sitemap->getSources($site->id) as $source) {
            /** @var ElementQuery $query */
            $query = $source['elementType']::find();
            Craft::configure($query, $source['criteria']);
            $query->siteId($site->id)->status('live')->uri(':notempty:')->orderBy(['elements.id' => SORT_ASC]);

            foreach ($query->each(100) as $element) {
                /** @var ElementInterface $element */
                if ($checked >= self::LIMIT) {
                    $limited = true;
                    break 2;
                }
                $checked++;

                $url = $element->getUrl();
                $data = $meta->getData($element);
                $defaults = $data->getDefaults();
                $issues = [];

                $title = trim($data->getFullTitle());
                $description = trim((string)$data->getDescription());

                if ($data->noindex) {
                    $issues['noindex'] = null;
                } else {
                    // Titles
                    $titleLength = mb_strlen($title);
                    if ($titleLength > self::TITLE_MAX) {
                        $issues['titleLong'] = Craft::t('seo-schema', '{n} characters, Google shows about {max}', ['n' => $titleLength, 'max' => self::TITLE_MAX]);
                    } elseif ($titleLength < self::TITLE_MIN) {
                        $issues['titleShort'] = Craft::t('seo-schema', '{n} characters', ['n' => $titleLength]);
                    }
                    $titles[mb_strtolower($title)][] = $element->id;

                    // Descriptions
                    $descriptionLength = mb_strlen($description);
                    if ($description === '') {
                        $issues['noDescription'] = null;
                    } elseif ($defaults->description && $description === trim($defaults->description)) {
                        $issues['defaultDescription'] = null;
                    } else {
                        if ($descriptionLength > self::DESCRIPTION_MAX) {
                            $issues['descriptionLong'] = Craft::t('seo-schema', '{n} characters, Google shows about {max}', ['n' => $descriptionLength, 'max' => self::DESCRIPTION_MAX]);
                        } elseif ($descriptionLength < self::DESCRIPTION_MIN) {
                            $issues['descriptionShort'] = Craft::t('seo-schema', '{n} characters', ['n' => $descriptionLength]);
                        }
                        $descriptions[mb_strtolower($description)][] = $element->id;
                    }

                    // Sharing image
                    $image = $data->getOgImage();
                    if (!$image) {
                        $issues['noImage'] = null;
                    } elseif (!trim((string)($image->alt ?? ''))) {
                        $issues['imageNoAlt'] = $image->title;
                    }

                    // Canonical
                    $canonical = $data->getCanonical();
                    if ($canonical && $url && rtrim($canonical, '/') !== rtrim($url, '/')) {
                        $issues['canonicalElsewhere'] = $canonical;
                    }

                    // Schema.org
                    $mapping = $schema->getMapping($element);
                    if ($mapping && empty($data->schema['disabled']) && $plugin->getSettings()->schemaEnabled) {
                        try {
                            $node = $schema->mainEntity($element, $data) ?? [];
                            $missing = $schema->missingRequired($mapping['type'], $node);
                            if ($missing) {
                                $issues['schemaMissing'] = $mapping['type'] . ': ' . implode(', ', $missing);
                            }
                        } catch (\Throwable $e) {
                            $issues['schemaMissing'] = $e->getMessage();
                        }
                    }
                }

                $pages[$element->id] = [
                    'id' => $element->id,
                    'title' => (string)$element->title,
                    'url' => $url,
                    'cpEditUrl' => $element->getCpEditUrl(),
                    'source' => $source['name'],
                    'seoTitle' => $title,
                    'description' => $description,
                    'issues' => $issues,
                ];
            }
        }

        // Results of the last crawl: what the HTML and links look like
        $crawl = $plugin->crawler->getResults($site->id);
        if ($crawl) {
            foreach ($crawl['pages'] as $crawled) {
                $id = $crawled['elementId'] ?? null;
                if (!$id || !isset($pages[$id])) {
                    continue;
                }
                $existing = $pages[$id]['issues'];
                foreach ($crawled['issues'] as $type => $detail) {
                    // Already reported from the field values
                    if ($type === 'descriptionTagMissing' && array_key_exists('noDescription', $existing)) {
                        continue;
                    }
                    if (array_key_exists('noindex', $existing) && !in_array($type, ['pageBroken', 'crawlFailed', 'pageRedirects', 'brokenLinks'], true)) {
                        continue;
                    }
                    $pages[$id]['issues'][$type] = $detail;
                }
            }
        }

        // Duplicates
        foreach ([['duplicateTitle', $titles], ['duplicateDescription', $descriptions]] as [$type, $groups]) {
            foreach ($groups as $ids) {
                if (count($ids) < 2) {
                    continue;
                }
                foreach ($ids as $id) {
                    $others = array_values(array_filter($ids, fn($other) => $other !== $id));
                    $pages[$id]['issues'][$type] = Craft::t('seo-schema', 'Also on: {pages}', [
                        'pages' => implode(', ', array_map(fn($other) => $pages[$other]['title'], array_slice($others, 0, 3)))
                            . (count($others) > 3 ? ' …' : ''),
                    ]);
                }
            }
        }

        // Counts and score
        $types = self::issueTypes();
        $counts = array_fill_keys(array_keys($types), 0);
        $severities = [self::ERROR => 0, self::WARNING => 0, self::NOTICE => 0, self::INFO => 0];
        $withoutErrors = 0;
        foreach ($pages as &$page) {
            uksort($page['issues'], fn($a, $b) => array_search($a, array_keys($types)) <=> array_search($b, array_keys($types)));
            $worst = null;
            foreach ($page['issues'] as $type => $detail) {
                $counts[$type]++;
                $severity = $types[$type][0];
                $severities[$severity]++;
                if (in_array($severity, [self::ERROR, self::WARNING], true) && $worst !== self::ERROR) {
                    $worst = $severity;
                }
            }
            $page['worst'] = $worst;
            if ($worst !== self::ERROR) {
                $withoutErrors++;
            }
        }
        unset($page);

        // Worst pages first
        $order = [self::ERROR => 0, self::WARNING => 1, null => 2];
        uasort($pages, fn($a, $b) => [$order[$a['worst']] ?? 2, -count($a['issues'])] <=> [$order[$b['worst']] ?? 2, -count($b['issues'])]);

        // Top issues: one row per issue type, worst first, then most pages
        $rank = [self::ERROR => 0, self::WARNING => 1, self::NOTICE => 2, self::INFO => 3];
        $top = [];
        foreach ($counts as $type => $count) {
            if ($count) {
                $top[] = ['type' => $type, 'severity' => $types[$type][0], 'label' => $types[$type][1], 'count' => $count];
            }
        }
        usort($top, fn($a, $b) => [$rank[$a['severity']], -$a['count']] <=> [$rank[$b['severity']], -$b['count']]);

        // Issues per level, counted per issue type (like most audit tools)
        $typeCounts = [self::ERROR => 0, self::WARNING => 0, self::NOTICE => 0, self::INFO => 0];
        foreach ($top as $row) {
            $typeCounts[$row['severity']]++;
        }

        $siteIssues = [];
        $siteTypes = self::siteIssueTypes();
        foreach (($crawl['siteIssues'] ?? []) as $type => $detail) {
            if (isset($siteTypes[$type])) {
                $siteIssues[] = ['type' => $type, 'severity' => $siteTypes[$type][0], 'label' => $siteTypes[$type][1], 'detail' => $detail];
                $typeCounts[$siteTypes[$type][0]]++;
            }
        }

        return [
            'pages' => array_values($pages),
            'counts' => $counts,
            'severities' => $severities,
            'issueTypeCounts' => $typeCounts,
            'top' => $top,
            'siteIssues' => $siteIssues,
            'checked' => $checked,
            'limited' => $limited,
            // Health score: share of pages without errors
            'score' => $checked ? (int)floor($withoutErrors / $checked * 100) : 100,
            'crawled' => $crawl ? ($crawl['finished'] ?? null) : null,
            'crawledPages' => $crawl['pagesCrawled'] ?? 0,
            'generated' => time(),
        ];
    }
}
