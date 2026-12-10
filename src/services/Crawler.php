<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\db\Query;
use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\StringHelper;
use craft\models\Site;
use DateTime;
use DOMDocument;
use DOMXPath;
use GuzzleHttp\Client;
use manonkindt\seoschema\jobs\CrawlJob;
use manonkindt\seoschema\Plugin;
use yii\base\Component;

/**
 * Crawls the site's own pages like a search engine would and checks the HTML
 * that actually comes out: tags, headings, structured data and internal links.
 * Runs in the queue; the results feed the SEO audit.
 */
class Crawler extends Component
{
    public const TABLE = '{{%seoschema_crawls}}';

    /** Pages fetched per crawl. */
    public const PAGE_LIMIT = 500;

    /** Extra internal URLs (linked to, but not one of our pages) whose status is checked. */
    public const LINK_LIMIT = 300;

    public const USER_AGENT = 'Mozilla/5.0 (compatible; SeoSchema-Audit/1.0; +https://craftcms.com)';

    private ?Client $client = null;

    // Running
    // -------------------------------------------------------------------------

    /**
     * Queues a crawl, unless one is already waiting or running.
     */
    public function start(Site $site): bool
    {
        $row = $this->getRow($site->id);
        if ($row && in_array($row['status'], ['queued', 'running'], true)) {
            // A crawl that has been "running" for an hour has died
            $updated = new DateTime($row['dateUpdated'], new \DateTimeZone('UTC'));
            if ($updated > new DateTime('-1 hour')) {
                return false;
            }
        }

        $this->saveRow($site->id, ['status' => 'queued', 'progress' => 0, 'total' => 0, 'error' => null]);
        Queue::push(new CrawlJob(['siteId' => $site->id]));
        return true;
    }

    public function getRow(int $siteId): ?array
    {
        return (new Query())->from(self::TABLE)->where(['siteId' => $siteId])->one() ?: null;
    }

    /**
     * The last finished crawl, decoded.
     */
    public function getResults(int $siteId): ?array
    {
        $row = $this->getRow($siteId);
        if (!$row || !$row['results']) {
            return null;
        }
        $results = Json::decodeIfJson($row['results']);
        return is_array($results) ? $results : null;
    }

    private function saveRow(int $siteId, array $values): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        Db::upsert(self::TABLE, array_merge([
            'siteId' => $siteId,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], $values), array_merge($values, ['dateUpdated' => $now]), [], false);
    }

    /**
     * @param callable|null $progress fn(int $done, int $total)
     */
    public function crawl(Site $site, ?callable $progress = null): array
    {
        $this->saveRow($site->id, [
            'status' => 'running',
            'dateStarted' => Db::prepareDateForDb(new DateTime()),
            'error' => null,
        ]);

        try {
            $results = $this->run($site, function(int $done, int $total) use ($site, $progress) {
                if ($done % 5 === 0 || $done === $total) {
                    $this->saveRow($site->id, ['progress' => $done, 'total' => $total]);
                }
                if ($progress) {
                    $progress($done, $total);
                }
            });
        } catch (\Throwable $e) {
            $this->saveRow($site->id, ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
            throw $e;
        }

        $this->saveRow($site->id, [
            'status' => 'done',
            'results' => Json::encode($results),
            'dateFinished' => Db::prepareDateForDb(new DateTime()),
        ]);
        Plugin::getInstance()->audit->invalidate();

        return $results;
    }

    // Crawling
    // -------------------------------------------------------------------------

    private function run(Site $site, callable $progress): array
    {
        $plugin = Plugin::getInstance();
        $siteUrl = rtrim((string)$site->getBaseUrl(), '/') . '/';
        $host = strtolower((string)parse_url($siteUrl, PHP_URL_HOST));

        // 1. Our pages, from the same sections as the sitemap
        $pages = [];
        foreach ($plugin->sitemap->getSources($site->id) as $source) {
            /** @var ElementQuery $query */
            $query = $source['elementType']::find();
            Craft::configure($query, $source['criteria']);
            $query->siteId($site->id)->status('live')->uri(':notempty:')->orderBy(['elements.id' => SORT_ASC]);
            foreach ($query->each(100) as $element) {
                if (count($pages) >= self::PAGE_LIMIT) {
                    break 2;
                }
                $url = $element->getUrl();
                if ($url) {
                    $pages[$this->key($url)] = [
                        'url' => $url,
                        'elementId' => $element->id,
                        'inSitemap' => $source['included'] && $plugin->getSettings()->sitemapEnabled,
                    ];
                }
            }
        }

        if (!preg_match('#^https?://#i', $siteUrl)) {
            throw new \RuntimeException(Craft::t('seo-schema', 'The base URL of {site} isn’t a full URL here ({url}). Use an absolute URL or environment variable for the site’s base URL.', [
                'site' => $site->name,
                'url' => $siteUrl,
            ]));
        }

        // The homepage first: if it can't be reached, stop with a clear message.
        $home = $this->fetch($siteUrl);
        if ($home['status'] >= 500) {
            throw new \RuntimeException(Craft::t('seo-schema', 'The homepage returns {status}. Is the site in maintenance or waiting for an update? Try again later.', ['status' => $home['status']]));
        }
        if ($home['status'] === 0 || $home['status'] === 401 || $home['status'] === 403) {
            throw new \RuntimeException(Craft::t('seo-schema', 'Couldn’t reach {url} ({error}). Is the site behind a password or firewall?', [
                'url' => $siteUrl,
                'error' => $home['error'] ?? $home['status'],
            ]));
        }

        $envNoindex = Craft::$app->env !== 'production' && $plugin->getSettings()->noindexOnNonProduction;

        // 2. Fetch and analyse each page
        $total = count($pages);
        $links = []; // target key => [source keys]
        $done = 0;
        foreach ($pages as $key => &$page) {
            $response = $this->key($page['url']) === $this->key($siteUrl) ? $home : $this->fetch($page['url']);
            $page['status'] = $response['status'];
            $page['location'] = $response['location'];
            $page['error'] = $response['error'];
            $page['html'] = null;

            if ($response['status'] >= 200 && $response['status'] < 300 && $response['body'] !== null) {
                $page['html'] = $this->analyse($response['body'], $page['url'], $host);
                // Outside production every page may carry noindex on purpose; then only the page's own setting counts.
                $page['html']['envNoindex'] = $envNoindex;
                if ($envNoindex) {
                    $element = Craft::$app->getElements()->getElementById($page['elementId'], null, $site->id);
                    $page['html']['noindex'] = $element && $plugin->meta->getData($element)->noindex;
                }
                foreach ($page['html']['links'] as $target) {
                    $links[$target][$key] = true;
                }
                unset($page['html']['links']);
            }

            $progress(++$done, $total);
        }
        unset($page);

        // 3. Status of linked URLs that aren't one of our pages
        $statuses = [];
        foreach ($pages as $key => $page) {
            $statuses[$key] = ['status' => $page['status'], 'location' => $page['location']];
        }
        $checked = 0;
        foreach (array_keys($links) as $target) {
            if (isset($statuses[$target]) || $checked >= self::LINK_LIMIT) {
                continue;
            }
            $response = $this->fetch($target, true);
            $statuses[$target] = ['status' => $response['status'], 'location' => $response['location']];
            $checked++;
        }

        // 4. Issues per page
        $result = [];
        foreach ($pages as $key => $page) {
            $result[] = [
                'url' => $page['url'],
                'elementId' => $page['elementId'],
                'status' => $page['status'],
                'issues' => $this->pageIssues($key, $page, $links, $statuses, $siteUrl),
            ];
        }

        return [
            'siteId' => $site->id,
            'pages' => $result,
            'siteIssues' => $this->siteIssues($site, $siteUrl, $pages),
            'pagesCrawled' => count($pages),
            'linksChecked' => $checked,
            'limited' => $total >= self::PAGE_LIMIT,
            'finished' => time(),
        ];
    }

    private function pageIssues(string $key, array $page, array $links, array $statuses, string $siteUrl): array
    {
        $issues = [];
        $status = $page['status'];

        if ($status === 0) {
            $issues['crawlFailed'] = $page['error'];
            return $issues;
        }
        if ($status >= 400) {
            $issues['pageBroken'] = (string)$status;
            return $issues;
        }
        if ($status >= 300) {
            $issues['pageRedirects'] = $status . ' → ' . $page['location'];
            return $issues;
        }

        $html = $page['html'];
        if (!$html) {
            return $issues;
        }

        // Head
        if (!$html['lang']) {
            $issues['langMissing'] = null;
        }
        if ($html['titles'] === 0) {
            $issues['titleTagMissing'] = null;
        } elseif ($html['titles'] > 1) {
            $issues['titleTagMultiple'] = (string)$html['titles'];
        }
        if (!$html['description'] && !$html['noindex']) {
            $issues['descriptionTagMissing'] = null;
        }
        // The plugin leaves out the canonical on noindex pages, which outside production is every page.
        if (!$html['canonical'] && !$html['noindex'] && empty($html['envNoindex'])) {
            $issues['canonicalMissing'] = null;
        }
        if ($html['ogMissing']) {
            $issues['ogIncomplete'] = implode(', ', $html['ogMissing']);
        }
        if (!$html['twitterCard']) {
            $issues['twitterCardMissing'] = null;
        }

        // Content
        if ($html['h1'] === 0) {
            $issues['h1Missing'] = null;
        } elseif ($html['h1'] > 1) {
            $issues['h1Multiple'] = (string)$html['h1'];
        }
        if ($html['imagesNoAlt']) {
            $issues['imagesNoAlt'] = implode(', ', array_slice($html['imagesNoAlt'], 0, 3)) . (count($html['imagesNoAlt']) > 3 ? ' …' : '');
        }
        if ($html['mixedContent']) {
            $issues['mixedContent'] = implode(', ', array_slice($html['mixedContent'], 0, 2));
        }

        // Structured data
        if ($html['jsonLdInvalid']) {
            $issues['jsonLdInvalid'] = null;
        } elseif (!$html['jsonLdTypes'] && !$html['noindex']) {
            $issues['structuredDataMissing'] = null;
        }

        // Links from this page
        $broken = [];
        $redirecting = [];
        foreach ($links as $target => $sources) {
            if (!isset($sources[$key]) || !isset($statuses[$target])) {
                continue;
            }
            $targetStatus = $statuses[$target]['status'];
            if ($targetStatus >= 400 || $targetStatus === 0) {
                $broken[] = $target . ' (' . ($targetStatus ?: '?') . ')';
            } elseif ($targetStatus >= 300) {
                $redirecting[] = $target;
            }
        }
        if ($broken) {
            $issues['brokenLinks'] = $this->shortList($broken, $siteUrl);
        }
        if ($redirecting) {
            $issues['linksToRedirect'] = $this->shortList($redirecting, $siteUrl);
        }

        // Links to this page
        $incoming = array_diff_key($links[$key] ?? [], [$key => true]);
        if (!$incoming && $key !== $this->key($siteUrl) && !$html['noindex']) {
            $issues['noIncomingLinks'] = null;
        }

        // Sitemap
        if (!$page['inSitemap'] && !$html['noindex']) {
            $issues['notInSitemap'] = null;
        }

        return $issues;
    }

    private function siteIssues(Site $site, string $siteUrl, array $pages): array
    {
        $issues = [];
        if (str_starts_with($siteUrl, 'http://')) {
            $issues['httpsMissing'] = $siteUrl;
        }
        $home = $pages[$this->key($siteUrl)]['html'] ?? null;
        if ($home && !array_intersect($home['jsonLdTypes'], ['Organization', 'LocalBusiness', 'Corporation', 'ProfessionalService', 'Restaurant', 'Store', 'NGO', 'EducationalOrganization']) && !$this->hasOrgSubtype($home['jsonLdTypes'])) {
            $issues['organizationMissing'] = null;
        }
        if (!Plugin::getInstance()->getSettings()->sitemapEnabled) {
            $issues['sitemapOff'] = null;
        }
        return $issues;
    }

    private function hasOrgSubtype(array $types): bool
    {
        foreach ($types as $type) {
            if (\manonkindt\seoschema\schema\Catalog::isLocalBusiness($type)) {
                return true;
            }
        }
        return false;
    }

    private function shortList(array $urls, string $siteUrl): string
    {
        $base = rtrim($siteUrl, '/');
        $short = array_map(fn($u) => str_starts_with($u, $base) ? (substr($u, strlen($base)) ?: '/') : $u, $urls);
        return implode(', ', array_slice($short, 0, 3)) . (count($short) > 3 ? ' … (+' . (count($short) - 3) . ')' : '');
    }

    // HTML
    // -------------------------------------------------------------------------

    /**
     * Pulls everything we check out of one page.
     */
    public function analyse(string $body, string $pageUrl, string $host): array
    {
        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($doc);

        $meta = function(string $attr, string $name) use ($xpath): ?string {
            $node = $xpath->query("//meta[translate(@$attr, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')='$name']/@content")->item(0);
            return $node ? trim($node->nodeValue) : null;
        };

        $robots = strtolower((string)$meta('name', 'robots'));

        $og = [];
        foreach (['og:title', 'og:description', 'og:image', 'og:url'] as $property) {
            if (!$meta('property', $property)) {
                $og[] = $property;
            }
        }

        // JSON-LD
        $types = [];
        $invalid = false;
        foreach ($xpath->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode(trim($script->textContent), true);
            if (!is_array($data)) {
                $invalid = true;
                continue;
            }
            array_walk_recursive($data, function($value, $key) use (&$types) {
                if ($key === '@type' && is_string($value)) {
                    $types[] = $value;
                }
            });
        }

        // Images without alt (decorative images use alt="", which is fine)
        $noAlt = [];
        foreach ($xpath->query('//img[not(@alt)]') as $img) {
            $src = $img->getAttribute('src') ?: $img->getAttribute('data-src');
            $noAlt[] = basename((string)parse_url($src, PHP_URL_PATH)) ?: 'img';
        }

        // Mixed content
        $mixed = [];
        if (str_starts_with($pageUrl, 'https://')) {
            foreach ($xpath->query('//img/@src | //script/@src | //iframe/@src | //link[@rel="stylesheet"]/@href | //source/@src') as $attr) {
                if (str_starts_with(strtolower(trim($attr->nodeValue)), 'http://')) {
                    $mixed[] = trim($attr->nodeValue);
                }
            }
        }

        // Internal links
        $links = [];
        foreach ($xpath->query('//a[@href]') as $a) {
            if (str_contains(strtolower($a->getAttribute('rel')), 'nofollow')) {
                continue;
            }
            $url = $this->resolve(trim($a->getAttribute('href')), $pageUrl);
            if ($url && strtolower((string)parse_url($url, PHP_URL_HOST)) === $host) {
                $links[$this->key($url)] = true;
            }
        }

        $html = $xpath->query('//html')->item(0);

        return [
            'lang' => $html ? trim($html->getAttribute('lang')) : '',
            'titles' => $xpath->query('//title[not(ancestor::svg)]')->length,
            'description' => (string)$meta('name', 'description'),
            'noindex' => str_contains($robots, 'noindex'),
            'canonical' => (bool)$xpath->query('//link[@rel="canonical"]/@href')->length,
            'ogMissing' => $og,
            'twitterCard' => (bool)$meta('name', 'twitter:card'),
            'h1' => $xpath->query('//h1')->length,
            'imagesNoAlt' => $noAlt,
            'mixedContent' => array_values(array_unique($mixed)),
            'jsonLdTypes' => array_values(array_unique($types)),
            'jsonLdInvalid' => $invalid,
            'links' => array_keys($links),
        ];
    }

    private function resolve(string $href, string $base): ?string
    {
        if ($href === '' || $href[0] === '#' || preg_match('#^(mailto|tel|javascript|data|sms|whatsapp):#i', $href)) {
            return null;
        }
        if (str_starts_with($href, '//')) {
            $href = parse_url($base, PHP_URL_SCHEME) . ':' . $href;
        } elseif (!preg_match('#^https?://#i', $href)) {
            $parts = parse_url($base);
            $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if ($href[0] === '/') {
                $href = $origin . $href;
            } else {
                $dir = preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/');
                $href = $origin . $dir . $href;
            }
        }
        return strtok($href, '#') ?: null;
    }

    /**
     * Comparable form of a URL: no fragment, no trailing slash (except the root).
     */
    private function key(string $url): string
    {
        $url = strtok($url, '#');
        $parts = parse_url($url);
        $path = rtrim($parts['path'] ?? '/', '/') ?: '/';
        return strtolower($parts['scheme'] ?? 'https') . '://' . strtolower($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    // HTTP
    // -------------------------------------------------------------------------

    /**
     * @return array{status: int, location: ?string, body: ?string, error: ?string}
     */
    private function fetch(string $url, bool $headOnly = false): array
    {
        $this->client ??= Craft::createGuzzleClient([
            'timeout' => 15,
            'connect_timeout' => 5,
            'allow_redirects' => false,
            'http_errors' => false,
            // Local dev sites (DDEV, Valet) often use their own certificates
            'verify' => Craft::$app->env === 'production' || !Craft::$app->getConfig()->getGeneral()->devMode,
            'headers' => ['User-Agent' => self::USER_AGENT, 'Accept' => 'text/html,*/*;q=0.8'],
        ]);

        try {
            $response = $this->client->request($headOnly ? 'HEAD' : 'GET', $url);
            $status = $response->getStatusCode();
            // Some servers don't do HEAD
            if ($headOnly && in_array($status, [403, 405, 501], true)) {
                $response = $this->client->request('GET', $url);
                $status = $response->getStatusCode();
            }
            $type = strtolower($response->getHeaderLine('Content-Type'));
            $body = !$headOnly && str_contains($type, 'html') ? (string)$response->getBody() : null;
            $location = $response->getHeaderLine('Location') ?: null;
            return [
                'status' => $status,
                'location' => $location ? $this->resolve($location, $url) : null,
                'body' => $body,
                'error' => null,
            ];
        } catch (\Throwable $e) {
            return ['status' => 0, 'location' => null, 'body' => null, 'error' => $e->getMessage()];
        }
    }
}
