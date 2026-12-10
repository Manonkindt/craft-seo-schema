<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\db\Query;
use craft\fields\MissingField;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use DateTime;
use manonkindt\seoschema\fields\SeoField;
use manonkindt\seoschema\models\Redirect;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\records\NotFoundRecord;
use manonkindt\seoschema\records\RedirectRecord;
use manonkindt\seoschema\schema\Catalog;
use yii\base\Component;

/**
 * Moves a site from the SEO Fields plugin to SEO & Schema.org.
 *
 * Two parts, because they live in different places:
 * - fields(): switches SEO Fields fields to our field type. This is project
 *   config, so run it locally and deploy it. The stored values stay where they
 *   are; our field reads the SEO Fields format.
 * - data(): site defaults, redirects, 404s, sitemap and schema settings. This is
 *   database data, so run it on every environment (or copy the database).
 */
class SeoFieldsImport extends Component
{
    /** End of the SEO Fields field type's class name. */
    public const FIELD_CLASS_SUFFIX = '\\seofields\\fields\\SeoField';

    public static function isLegacyFieldClass(?string $class): bool
    {
        return $class !== null && str_ends_with($class, self::FIELD_CLASS_SUFFIX);
    }

    private const T_DEFAULTS = '{{%seofields_data}}';
    private const T_REDIRECTS = '{{%seofields_redirects}}';
    private const T_404 = '{{%seofields_404}}';

    /** SEO Fields' own default robots.txt: not worth importing. */
    private const DEFAULT_ROBOTS_MARKER = '# local - disallow all';

    /** Extra hosts whose URLs become paths (staging, old domains). */
    private array $ownHosts = [];

    public function isAvailable(): bool
    {
        return $this->tableExists(self::T_DEFAULTS)
            || $this->tableExists(self::T_REDIRECTS)
            || $this->getLegacyFields() !== [];
    }

    private function tableExists(string $table): bool
    {
        return Craft::$app->getDb()->tableExists($table);
    }

    /**
     * What there is to import.
     */
    public function summary(): array
    {
        return [
            'fields' => array_map(fn($f) => ['name' => $f->name, 'handle' => $f->handle], $this->getLegacyFields()),
            'sites' => $this->tableExists(self::T_DEFAULTS) ? (int)(new Query())->from(self::T_DEFAULTS)->count() : 0,
            'redirects' => $this->tableExists(self::T_REDIRECTS) ? (int)(new Query())->from(self::T_REDIRECTS)->count() : 0,
            'notFound' => $this->tableExists(self::T_404) ? (int)(new Query())->from(self::T_404)->where(['handled' => false])->count() : 0,
            'hosts' => $this->destinationHosts(),
        ];
    }

    /**
     * Hosts of full-URL redirect destinations that aren't one of our sites,
     * e.g. a staging or old domain. The admin decides which ones are "ours".
     *
     * @return array<string, int> host => number of redirects
     */
    public function destinationHosts(): array
    {
        if (!$this->tableExists(self::T_REDIRECTS)) {
            return [];
        }
        $own = $this->siteHosts();
        $hosts = [];
        foreach ((new Query())->select(['redirect'])->from(self::T_REDIRECTS)->column() as $url) {
            if (preg_match('#^https?://#i', (string)$url)) {
                $host = strtolower((string)parse_url($url, PHP_URL_HOST));
                if ($host && !in_array($host, $own, true)) {
                    $hosts[$host] = ($hosts[$host] ?? 0) + 1;
                }
            }
        }
        arsort($hosts);
        return $hosts;
    }

    // Fields
    // -------------------------------------------------------------------------

    /**
     * SEO Fields fields, whether the plugin is still installed or not.
     */
    public function getLegacyFields(): array
    {
        return array_values(array_filter(
            Craft::$app->getFields()->getAllFields(),
            fn($field) => self::isLegacyFieldClass(get_class($field))
                || ($field instanceof MissingField && self::isLegacyFieldClass($field->expectedType)),
        ));
    }

    /**
     * @return array{converted: string[], errors: string[]}
     */
    public function fields(): array
    {
        $result = ['converted' => [], 'errors' => []];

        if (!Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $result['errors'][] = Craft::t('seo-schema', 'Admin changes are off here. Switch the fields locally and deploy project config.');
            return $result;
        }

        $fieldsService = Craft::$app->getFields();
        foreach ($this->getLegacyFields() as $old) {
            $settings = $old instanceof MissingField ? (array)$old->settings : $old->getSettings();
            $tabs = $settings['tabs'] ?? [];

            $new = $fieldsService->createField([
                'type' => SeoField::class,
                'id' => $old->id,
                'uid' => $old->uid,
                'name' => $old->name,
                'handle' => $old->handle,
                'context' => $old->context,
                'instructions' => $old->instructions,
                'searchable' => $old->searchable,
                'translationMethod' => $old->translationMethod,
                'translationKeyFormat' => $old->translationKeyFormat,
                'settings' => [
                    'showSocial' => !is_array($tabs) || !array_key_exists('facebook', $tabs) || !empty($tabs['facebook']),
                    'showAdvanced' => true,
                    'showSchema' => true,
                ],
            ]);

            if ($fieldsService->saveField($new)) {
                $result['converted'][] = $old->handle;
            } else {
                $result['errors'][] = $old->handle . ': ' . implode(' ', $new->getFirstErrors());
            }
        }

        return $result;
    }

    // Data
    // -------------------------------------------------------------------------

    /**
     * @return array{defaults: int, redirects: int, redirectsSkipped: int, notFound: int, sitemapExcluded: int, schemaMappings: int, robots: bool, errors: string[]}
     */
    public function data(array $ownHosts = []): array
    {
        $this->ownHosts = array_map(fn($h) => strtolower(trim($h)), array_filter($ownHosts));

        $result = [
            'defaults' => 0,
            'redirects' => 0,
            'redirectsSkipped' => 0,
            'notFound' => 0,
            'sitemapExcluded' => 0,
            'schemaMappings' => 0,
            'robots' => false,
            'errors' => [],
        ];

        if ($this->tableExists(self::T_DEFAULTS)) {
            $this->importDefaults($result);
            $this->importSettings($result);
        }
        // 404s first: saving a redirect removes the 404s it now handles.
        if ($this->tableExists(self::T_404)) {
            $this->importNotFound($result);
        }
        if ($this->tableExists(self::T_REDIRECTS)) {
            $this->importRedirects($result);
        }

        return $result;
    }

    private function importDefaults(array &$result): void
    {
        $sites = Craft::$app->getSites();
        $service = Plugin::getInstance()->defaults;

        foreach ((new Query())->from(self::T_DEFAULTS)->all() as $row) {
            if (!$sites->getSiteById((int)$row['siteId'])) {
                continue;
            }
            $meta = Json::decodeIfJson((string)$row['defaultMeta']) ?: [];
            if (!is_array($meta)) {
                continue;
            }

            $defaults = $service->getForSite((int)$row['siteId']);
            $siteName = trim((string)($meta['defaultSiteTitle'] ?? ''));
            $description = trim((string)($meta['defaultMetaDescription'] ?? ''));
            $image = $meta['defaultImage'] ?? null;
            $image = is_array($image) ? reset($image) : $image;
            $separator = trim((string)($meta['titleSeperator'] ?? ''));

            if ($siteName !== '') {
                $defaults->siteName = $siteName;
                $defaults->orgName ??= $siteName;
            }
            if ($description !== '') {
                $defaults->description = $description;
            }
            if ($image) {
                $defaults->imageId = (int)$image;
            }
            if ($separator !== '') {
                $defaults->titleTemplate = '{title} ' . $separator . ' {siteName}';
            }

            if ($service->save($defaults)) {
                $result['defaults']++;
            } else {
                $result['errors'][] = Craft::t('seo-schema', 'Site defaults for site {id}: {error}', [
                    'id' => $row['siteId'],
                    'error' => implode(' ', $defaults->getFirstErrors()),
                ]);
            }
        }
    }

    /**
     * Sitemap sections, schema types per section and a custom robots.txt, taken from the primary site.
     */
    private function importSettings(array &$result): void
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $primaryId = Craft::$app->getSites()->getPrimarySite()->id;
        $row = (new Query())->from(self::T_DEFAULTS)->where(['siteId' => $primaryId])->one()
            ?? (new Query())->from(self::T_DEFAULTS)->orderBy(['id' => SORT_ASC])->one();
        if (!$row) {
            return;
        }

        $changes = [];

        // Sitemap: SEO Fields lists sections that are on; everything else was off.
        $sitemap = Json::decodeIfJson((string)$row['sitemap']);
        if (is_array($sitemap) && $sitemap) {
            $exclude = [];
            foreach (Craft::$app->getEntries()->getAllSections() as $section) {
                if (($sitemap['entry'][$section->id]['enabled'] ?? null) !== 'on') {
                    $exclude[] = 'section:' . $section->uid;
                }
            }
            foreach (Craft::$app->getCategories()->getAllGroups() as $group) {
                if (($sitemap['category'][$group->id]['enabled'] ?? null) !== 'on') {
                    $exclude[] = 'group:' . $group->uid;
                }
            }
            $changes['sitemapExclude'] = $exclude;
            $result['sitemapExcluded'] = count($exclude);
        }

        // Schema: SEO Fields picks a type per section; we map per entry type.
        $schema = Json::decodeIfJson((string)($row['schema'] ?? ''));
        if (is_array($schema) && !empty($schema['sections'])) {
            $mappings = $settings->schemaMappings;
            foreach ($schema['sections'] as $sectionId => $class) {
                $type = substr(strrchr('\\' . $class, '\\'), 1);
                $definition = Catalog::type($type);
                $section = Craft::$app->getEntries()->getSectionById((int)$sectionId);
                if (!$definition || !$section) {
                    continue; // WebPage and types we don't support: WebPage is added automatically anyway
                }
                foreach ($section->getEntryTypes() as $entryType) {
                    if (isset($mappings[$entryType->uid])) {
                        continue;
                    }
                    $values = [];
                    foreach ($definition['properties'] as $path => $property) {
                        if (!empty($property['default'])) {
                            $values[$path] = $property['default'];
                        }
                    }
                    $mappings[$entryType->uid] = ['type' => $type, 'values' => Schema::packValues($values)];
                    $result['schemaMappings']++;
                }
            }
            $changes['schemaMappings'] = $mappings;
        }

        // robots.txt: only when it was changed from SEO Fields' default.
        $robots = trim(str_replace("\r", '', (string)$row['robots']));
        if ($robots !== '' && !str_contains($robots, self::DEFAULT_ROBOTS_MARKER) && empty($settings->robotsTxt)) {
            $changes['robotsTxt'] = $robots;
            $result['robots'] = true;
        }

        if ($changes && !Craft::$app->getPlugins()->savePluginSettings($plugin, $changes)) {
            $result['errors'][] = Craft::t('seo-schema', 'Couldn’t save the sitemap, schema and robots.txt settings (are admin changes off here?).');
            $result['sitemapExcluded'] = $result['schemaMappings'] = 0;
            $result['robots'] = false;
        }
    }

    private function importRedirects(array &$result): void
    {
        $service = Plugin::getInstance()->redirects;
        $siteHosts = array_merge($this->siteHosts(), $this->ownHosts);

        // Newest first: SEO Fields sometimes stored the same old URL several times; the last one wins.
        foreach ((new Query())->from(self::T_REDIRECTS)->orderBy(['id' => SORT_DESC])->each() as $row) {
            $source = $this->toPath((string)$row['pattern'], $siteHosts, true);
            $destination = $this->toPath((string)$row['redirect'], $siteHosts, false);
            $siteId = $row['siteId'] ? (int)$row['siteId'] : null;
            $matchType = ($row['matchType'] ?? 'exact') === 'regexMatch' ? Redirect::MATCH_REGEX : Redirect::MATCH_EXACT;
            if ($matchType === Redirect::MATCH_REGEX) {
                [$source, $destination] = self::convertRegex($source, $destination);
            }

            $redirect = new Redirect([
                'siteId' => $siteId && Craft::$app->getSites()->getSiteById($siteId) ? $siteId : null,
                'sourceUrl' => $source,
                'matchType' => $matchType,
                'destinationUrl' => $destination,
                'statusCode' => in_array((int)$row['method'], Redirect::STATUS_CODES, true) ? (int)$row['method'] : 301,
                'enabled' => true,
                'note' => Craft::t('seo-schema', 'Imported from SEO Fields'),
            ]);

            // Already there (from an earlier import, or added by hand)
            $existing = $matchType === Redirect::MATCH_EXACT
                ? ['sourceKey' => $redirect->getSourceKey(), 'siteId' => $redirect->siteId]
                : ['sourceUrl' => $source, 'matchType' => $matchType, 'siteId' => $redirect->siteId];
            if (RedirectRecord::find()->where($existing)->exists()) {
                $result['redirectsSkipped']++;
                continue;
            }

            if (!$service->save($redirect)) {
                $result['redirectsSkipped']++;
                $result['errors'][] = $source . ': ' . implode(' ', $redirect->getFirstErrors());
                continue;
            }

            // Keep the history
            Db::update(RedirectRecord::TABLE, [
                'hits' => (int)$row['counter'],
                'lastHit' => $row['dateLastHit'],
            ], ['id' => $redirect->id], [], false);
            $result['redirects']++;
        }
    }

    private function importNotFound(array &$result): void
    {
        $redirects = Plugin::getInstance()->redirects;
        $now = Db::prepareDateForDb(new DateTime());

        $query = (new Query())
            ->from(self::T_404)
            ->where(['handled' => false])
            ->orderBy(['counter' => SORT_DESC]);

        foreach ($query->each(500) as $row) {
            if (!Craft::$app->getSites()->getSiteById((int)$row['siteId'])) {
                continue;
            }
            $url = (string)$row['urlPath'];
            if ($url === '') {
                continue;
            }
            if (!empty($row['urlParams'])) {
                $url .= '?' . ltrim((string)$row['urlParams'], '?');
            }
            $url = mb_substr(Redirects::stripTracking('/' . ltrim($url, '/')), 0, 1000);
            if ($redirects->isIgnored($url)) {
                continue;
            }

            $hits = max(1, (int)$row['counter']);
            Db::upsert(NotFoundRecord::TABLE, [
                'siteId' => (int)$row['siteId'],
                'url' => $url,
                'urlHash' => sha1(mb_strtolower($url)),
                'referrer' => $row['referrer'] ? mb_substr((string)$row['referrer'], 0, 1000) : null,
                'hits' => $hits,
                'lastHit' => $row['dateLastHit'] ?? $now,
                'ignored' => false,
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ], [
                'hits' => $hits,
                'lastHit' => $row['dateLastHit'] ?? $now,
            ], [], false);
            $result['notFound']++;
        }
    }

    // Helpers
    // -------------------------------------------------------------------------

    /**
     * SEO Fields replaces only the matching part of the path (preg_replace), so
     * "/cases" → "/werk" sends "/cases/x" to "/werk/x". We replace the whole
     * URL, so we keep what comes before and after the match in extra groups.
     *
     * @return array{0: string, 1: string}
     */
    public static function convertRegex(string $pattern, string $destination): array
    {
        if (str_starts_with($pattern, '^') && str_ends_with($pattern, '$')) {
            return [$pattern, $destination];
        }
        if (@preg_match('#' . str_replace('#', '\\#', $pattern) . '|#', '', $m, PREG_UNMATCHED_AS_NULL) === false) {
            return [$pattern, $destination]; // invalid: validation will report it
        }
        $groups = count($m) - 1;

        // Existing $n move up one, because the prefix becomes group 1
        $shifted = preg_replace_callback('/\$(\d+)/', fn($x) => '$' . ((int)$x[1] + 1), $destination);
        $prefix = preg_match('#^https?://#i', $destination) ? '' : '$1';
        $suffix = '$' . ($groups + 2);

        return ['^(.*?)' . $pattern . '(.*)$', $prefix . $shifted . $suffix];
    }

    /**
     * @return string[] lowercase hosts of all sites
     */
    private function siteHosts(): array
    {
        $hosts = [];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $host = parse_url((string)$site->getBaseUrl(), PHP_URL_HOST);
            if ($host) {
                $hosts[] = strtolower($host);
                $hosts[] = 'www.' . preg_replace('/^www\./', '', strtolower($host));
                $hosts[] = preg_replace('/^www\./', '', strtolower($host));
            }
        }
        return array_unique($hosts);
    }

    /**
     * Full URLs on one of our own hosts become paths, so they survive a domain change.
     * Sources always become paths.
     */
    private function toPath(string $url, array $siteHosts, bool $always): string
    {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            return $url;
        }
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!$always && !in_array($host, $siteHosts, true)) {
            return $url;
        }
        $path = (string)parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        return ($path === '' ? '/' : $path) . ($query ? '?' . $query : '');
    }
}
