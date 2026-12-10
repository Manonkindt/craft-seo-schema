<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\elements\Entry;
use craft\events\ElementEvent;
use craft\events\ExceptionEvent;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use manonkindt\seoschema\models\Redirect;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\records\NotFoundRecord;
use manonkindt\seoschema\records\RedirectRecord;
use Twig\Error\RuntimeError as TwigRuntimeError;
use yii\base\Component;
use yii\caching\TagDependency;
use yii\db\Expression;
use yii\web\HttpException;

/**
 * Redirects and the 404 log.
 *
 * Redirects only kick in when Craft would show a 404, so they never hide an
 * existing page.
 */
class Redirects extends Component
{
    public const CACHE_TAG = 'seo-schema:redirects';

    /** URIs of elements before they were saved: [elementId][siteId] => uri */
    private array $oldUris = [];

    // URL helpers
    // -------------------------------------------------------------------------

    /**
     * Normalises a URL to the key used for exact matching: root-relative path
     * (plus query if there is one), decoded, lowercase, no trailing slash.
     */
    public static function normalizeKey(string $url): string
    {
        $url = trim($url);
        if (preg_match('#^(https?:)?//[^/]+(.*)$#i', $url, $m)) {
            $url = $m[2];
        }
        [$path, $query] = array_pad(explode('?', $url, 2), 2, null);
        $path = '/' . ltrim(rawurldecode((string)$path), '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        $key = mb_strtolower($path);
        if ($query !== null && $query !== '') {
            $key .= '?' . $query;
        }
        return mb_substr($key, 0, 500);
    }

    public static function regexPattern(string $source): string
    {
        return '#' . str_replace('#', '\#', $source) . '#i';
    }

    public static function wildcardPattern(string $source): string
    {
        $source = self::normalizeKey($source);
        $parts = array_map(fn($p) => preg_quote($p, '#'), explode('*', $source));
        return '#^' . implode('(.*)', $parts) . '/?$#i';
    }

    // Lookup
    // -------------------------------------------------------------------------

    /**
     * Finds the redirect for a request URL (root-relative, with query).
     *
     * @return array{0: Redirect, 1: ?string}|null [redirect, destination URL or null for 410]
     */
    public function match(string $url, Site $site): ?array
    {
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        $keys = array_unique(array_filter([
            $query !== '' ? self::normalizeKey($path . '?' . $query) : null,
            self::normalizeKey($path),
        ]));

        // 1. Exact matches (site-specific first, then with query first)
        $rows = (new Query())
            ->from(RedirectRecord::TABLE)
            ->where(['sourceKey' => $keys, 'matchType' => Redirect::MATCH_EXACT, 'enabled' => true])
            ->andWhere(['or', ['siteId' => null], ['siteId' => $site->id]])
            ->all();
        if ($rows) {
            usort($rows, function($a, $b) use ($keys) {
                return [($a['siteId'] === null), array_search($a['sourceKey'], $keys)]
                    <=> [($b['siteId'] === null), array_search($b['sourceKey'], $keys)];
            });
            $redirect = $this->createModel($rows[0]);
            return [$redirect, $this->destination($redirect, [], $site, $query)];
        }

        // 2. Wildcards and regular expressions, in the order they were added
        $decodedPath = rawurldecode($path);
        foreach ($this->getPatternRedirects($site->id) as $redirect) {
            if ($redirect->matchType === Redirect::MATCH_WILDCARD) {
                $subject = self::normalizeKey($decodedPath);
                $pattern = self::wildcardPattern($redirect->sourceUrl);
            } else {
                $subject = $query !== '' ? $decodedPath . '?' . $query : $decodedPath;
                $pattern = self::regexPattern($redirect->sourceUrl);
            }
            if (@preg_match($pattern, $subject, $matches)) {
                return [$redirect, $this->destination($redirect, $matches, $site, $query)];
            }
        }

        return null;
    }

    /**
     * @return Redirect[]
     */
    private function getPatternRedirects(int $siteId): array
    {
        $rows = Craft::$app->getCache()->getOrSet(
            "seo-schema:pattern-redirects:$siteId",
            fn() => (new Query())
                ->from(RedirectRecord::TABLE)
                ->where(['matchType' => [Redirect::MATCH_WILDCARD, Redirect::MATCH_REGEX], 'enabled' => true])
                ->andWhere(['or', ['siteId' => null], ['siteId' => $siteId]])
                ->orderBy(['id' => SORT_ASC])
                ->all(),
            null,
            new TagDependency(['tags' => [self::CACHE_TAG]])
        );
        return array_map(fn($row) => $this->createModel($row), $rows);
    }

    private function destination(Redirect $redirect, array $matches, Site $site, string $query): ?string
    {
        if ($redirect->statusCode === 410) {
            return null;
        }

        if ($redirect->destinationElementId) {
            $element = Craft::$app->getElements()->getElementById($redirect->destinationElementId, null, $site->id)
                ?? Craft::$app->getElements()->getElementById($redirect->destinationElementId);
            $url = $element?->getUrl();
            if (!$url) {
                return null;
            }
        } else {
            $url = (string)$redirect->destinationUrl;
            // $1, $2… from wildcards / regex groups
            if ($matches) {
                $url = preg_replace_callback('/\$(\d+)/', fn($m) => $matches[(int)$m[1]] ?? '', $url);
            }
        }

        if ($query !== '' && !str_contains($url, '?') && !str_contains($redirect->sourceUrl, '?') && Plugin::getInstance()->getSettings()->redirectKeepQueryString) {
            $url .= '?' . $query;
        }

        return $url;
    }

    // Handling 404s
    // -------------------------------------------------------------------------

    public function handleException(ExceptionEvent $event): void
    {
        $exception = $event->exception;
        if ($exception instanceof TwigRuntimeError && $exception->getPrevious()) {
            $exception = $exception->getPrevious();
        }
        if (!$exception instanceof HttpException || $exception->statusCode !== 404) {
            return;
        }

        $request = Craft::$app->getRequest();
        if ($request->getIsConsoleRequest() || !$request->getIsSiteRequest() || $request->getIsActionRequest() || $request->getIsLivePreview()) {
            return;
        }

        $settings = Plugin::getInstance()->getSettings();
        $site = Craft::$app->getSites()->getCurrentSite();
        $url = $request->getUrl();

        try {
            if ($settings->redirectsEnabled && ($match = $this->match($url, $site))) {
                [$redirect, $destination] = $match;
                $this->registerHit($redirect);

                if ($redirect->statusCode === 410) {
                    $exception->statusCode = 410;
                    return;
                }
                if ($destination) {
                    Craft::$app->getResponse()->redirect($destination, $redirect->statusCode)->send();
                    Craft::$app->end();
                }
            }

            if ($settings->logNotFound) {
                $this->logNotFound($site->id, $url, $request->getReferrer());
            }
        } catch (\yii\base\ExitException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Never turn a 404 into a 500 because of logging.
            Craft::error('SEO & Schema.org could not handle a 404: ' . $e->getMessage(), __METHOD__);
        }
    }

    public function registerHit(Redirect $redirect): void
    {
        Db::update(RedirectRecord::TABLE, [
            'hits' => new Expression('[[hits]] + 1'),
            'lastHit' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $redirect->id], [], false);
    }

    /**
     * Drops tracking parameters (utm_*, gclid…) so one 404 isn't logged in ten variants.
     */
    public static function stripTracking(string $url): string
    {
        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        if ($query === '') {
            return $path;
        }
        parse_str($query, $params);
        $params = array_filter($params, fn($key) => !preg_match('/^(utm_|gclid|gbraid|wbraid|fbclid|msclkid|mc_cid|mc_eid|_ga|_gl|ref$)/i', (string)$key), ARRAY_FILTER_USE_KEY);
        return $params ? $path . '?' . http_build_query($params) : $path;
    }

    public function logNotFound(int $siteId, string $url, ?string $referrer): void
    {
        $url = mb_substr(self::stripTracking($url), 0, 1000);
        if ($this->isIgnored($url)) {
            return;
        }

        $now = Db::prepareDateForDb(new DateTime());
        Db::upsert(NotFoundRecord::TABLE, [
            'siteId' => $siteId,
            'url' => $url,
            'urlHash' => sha1(mb_strtolower($url)),
            'referrer' => $referrer ? mb_substr($referrer, 0, 1000) : null,
            'hits' => 1,
            'lastHit' => $now,
            'ignored' => false,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => \craft\helpers\StringHelper::UUID(),
        ], [
            'hits' => new Expression('[[hits]] + 1'),
            'lastHit' => $now,
            'dateUpdated' => $now,
            'referrer' => $referrer ? mb_substr($referrer, 0, 1000) : new Expression('[[referrer]]'),
        ], [], false);
    }

    /**
     * Patterns from the settings (one per line, * as wildcard) that are never logged.
     */
    public function isIgnored(string $url): bool
    {
        $path = strtok($url, '?') ?: '/';
        foreach (preg_split('/\R/', (string)Plugin::getInstance()->getSettings()->notFoundIgnore) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $pattern = '#^' . str_replace('\*', '.*', preg_quote($line, '#')) . '$#i';
            if (preg_match($pattern, $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes old 404s (runs with Craft's garbage collection).
     */
    public function pruneNotFound(): void
    {
        $days = Plugin::getInstance()->getSettings()->notFoundRetentionDays;
        if ($days > 0) {
            Db::delete(NotFoundRecord::TABLE, ['<', 'lastHit', Db::prepareDateForDb(new DateTime("-$days days"))]);
        }
    }

    /**
     * Removes 404s that a redirect now catches.
     */
    public function clearHandledNotFound(Redirect $redirect): int
    {
        $sites = $redirect->siteId ? [Craft::$app->getSites()->getSiteById($redirect->siteId)] : Craft::$app->getSites()->getAllSites();
        $ids = [];
        foreach ((new Query())->from(NotFoundRecord::TABLE)->select(['id', 'siteId', 'url'])->where(['siteId' => array_map(fn($s) => $s->id, array_filter($sites))])->all() as $row) {
            $site = Craft::$app->getSites()->getSiteById($row['siteId']);
            if (!$site) {
                continue;
            }
            $match = $this->match($row['url'], $site);
            if ($match && $match[0]->id === $redirect->id) {
                $ids[] = $row['id'];
            }
        }
        return $ids ? Db::delete(NotFoundRecord::TABLE, ['id' => $ids]) : 0;
    }

    // CRUD
    // -------------------------------------------------------------------------

    public function getById(int $id): ?Redirect
    {
        $row = (new Query())->from(RedirectRecord::TABLE)->where(['id' => $id])->one();
        return $row ? $this->createModel($row) : null;
    }

    public function save(Redirect $redirect, bool $runValidation = true): bool
    {
        $redirect->sourceUrl = trim($redirect->sourceUrl);
        if ($redirect->matchType !== Redirect::MATCH_REGEX && !preg_match('#^(https?:)?//#i', $redirect->sourceUrl)) {
            $redirect->sourceUrl = '/' . ltrim($redirect->sourceUrl, '/');
        }
        if ($redirect->destinationUrl !== null) {
            $redirect->destinationUrl = trim($redirect->destinationUrl) ?: null;
        }
        if ($redirect->statusCode === 410) {
            $redirect->destinationUrl = null;
            $redirect->destinationElementId = null;
        }

        if ($runValidation && !$redirect->validate()) {
            return false;
        }

        $record = $redirect->id ? RedirectRecord::findOne($redirect->id) : null;
        $record ??= new RedirectRecord();
        $record->siteId = $redirect->siteId;
        $record->sourceUrl = $redirect->sourceUrl;
        $record->sourceKey = $redirect->getSourceKey();
        $record->matchType = $redirect->matchType;
        $record->destinationUrl = $redirect->destinationElementId ? null : $redirect->destinationUrl;
        $record->destinationElementId = $redirect->destinationElementId;
        $record->statusCode = $redirect->statusCode;
        $record->enabled = $redirect->enabled;
        $record->note = $redirect->note;
        $record->automatic = $redirect->automatic;
        if (!$record->save(false)) {
            return false;
        }
        $redirect->id = $record->id;

        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
        $this->clearHandledNotFound($redirect);
        return true;
    }

    public function delete(array $ids): int
    {
        $count = Db::delete(RedirectRecord::TABLE, ['id' => $ids]);
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
        return $count;
    }

    public function createModel(array $row): Redirect
    {
        return new Redirect([
            'id' => (int)$row['id'],
            'siteId' => $row['siteId'] !== null ? (int)$row['siteId'] : null,
            'sourceUrl' => $row['sourceUrl'],
            'matchType' => $row['matchType'],
            'destinationUrl' => $row['destinationUrl'],
            'destinationElementId' => $row['destinationElementId'] !== null ? (int)$row['destinationElementId'] : null,
            'statusCode' => (int)$row['statusCode'],
            'enabled' => (bool)$row['enabled'],
            'hits' => (int)$row['hits'],
            'lastHit' => $row['lastHit'] ? new DateTime($row['lastHit'], new \DateTimeZone('UTC')) : null,
            'note' => $row['note'],
            'automatic' => (bool)$row['automatic'],
            'dateCreated' => $row['dateCreated'] ? new DateTime($row['dateCreated'], new \DateTimeZone('UTC')) : null,
            'dateUpdated' => $row['dateUpdated'] ? new DateTime($row['dateUpdated'], new \DateTimeZone('UTC')) : null,
        ]);
    }

    // Automatic redirects when a URL changes
    // -------------------------------------------------------------------------

    public function beforeElementSave(ElementInterface $element): void
    {
        if (!$this->shouldTrack($element)) {
            return;
        }
        // Keep the first snapshot: nested saves/slug updates happen after it.
        $this->oldUris[$element->id] ??= $this->currentUris($element->id);
    }

    public function afterElementSave(ElementInterface $element): void
    {
        if (!$this->shouldTrack($element) || !isset($this->oldUris[$element->id])) {
            return;
        }
        $old = $this->oldUris[$element->id];
        unset($this->oldUris[$element->id]);
        $new = $this->currentUris($element->id);

        foreach ($old as $siteId => $oldUri) {
            $newUri = $new[$siteId] ?? null;
            if ($oldUri === null || $newUri === null || $oldUri === $newUri) {
                continue;
            }
            $this->createAutomaticRedirect($element->id, (int)$siteId, $oldUri, $newUri);
        }
    }

    private function shouldTrack(ElementInterface $element): bool
    {
        return $element->id
            && !$element->propagating
            && Plugin::getInstance()->getSettings()->redirectOnUriChange
            && !ElementHelper::isDraftOrRevision($element)
            && $element::hasUris();
    }

    /**
     * @return array<int, ?string> siteId => uri, only for live (enabled) versions
     */
    private function currentUris(int $elementId): array
    {
        $rows = (new Query())
            ->select(['siteId', 'uri', 'enabled'])
            ->from(\craft\db\Table::ELEMENTS_SITES)
            ->where(['elementId' => $elementId])
            ->all();
        $uris = [];
        foreach ($rows as $row) {
            $uris[(int)$row['siteId']] = $row['enabled'] && $row['uri'] && $row['uri'] !== '__home__' ? $row['uri'] : null;
        }
        return $uris;
    }

    private function createAutomaticRedirect(int $elementId, int $siteId, string $oldUri, string $newUri): void
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        if (!$site) {
            return;
        }
        $oldPath = $this->sitePath($site, $oldUri);
        $newPath = $this->sitePath($site, $newUri);

        // Someone reused the new URL before: drop the redirect that would now hide the page.
        Db::delete(RedirectRecord::TABLE, [
            'sourceKey' => self::normalizeKey($newPath),
            'matchType' => Redirect::MATCH_EXACT,
            'siteId' => [$siteId, null],
        ]);

        $existing = (new Query())->from(RedirectRecord::TABLE)
            ->where(['sourceKey' => self::normalizeKey($oldPath), 'matchType' => Redirect::MATCH_EXACT, 'siteId' => $siteId])
            ->one();

        $redirect = $existing ? $this->createModel($existing) : new Redirect([
            'siteId' => $siteId,
            'sourceUrl' => $oldPath,
            'statusCode' => 301,
            'automatic' => true,
        ]);
        $redirect->destinationElementId = $elementId;
        $redirect->destinationUrl = null;
        $redirect->enabled = true;

        $this->save($redirect, false);
        TagDependency::invalidate(Craft::$app->getCache(), self::CACHE_TAG);
    }

    private function sitePath(Site $site, string $uri): string
    {
        $basePath = (string)parse_url((string)$site->getBaseUrl(), PHP_URL_PATH);
        return '/' . trim(trim($basePath, '/') . '/' . $uri, '/');
    }

    // CSV
    // -------------------------------------------------------------------------

    /**
     * Imports rows of [old URL, new URL, status code, match type].
     *
     * @return array{created: int, skipped: int, errors: string[]}
     */
    public function import(array $rows, ?int $siteId): array
    {
        $created = 0;
        $skipped = 0;
        $errors = [];
        foreach ($rows as $i => $row) {
            $row = array_map(fn($v) => trim((string)$v), $row);
            if (!array_filter($row) || ($i === 0 && preg_match('/^(source|from|van|oud|old)/i', $row[0] ?? ''))) {
                continue;
            }
            $redirect = new Redirect([
                'siteId' => $siteId,
                'sourceUrl' => $row[0] ?? '',
                'destinationUrl' => ($row[1] ?? '') ?: null,
                'statusCode' => in_array((int)($row[2] ?? 301), Redirect::STATUS_CODES, true) ? (int)($row[2] ?? 301) : 301,
                'matchType' => in_array($row[3] ?? '', array_keys(Redirect::matchOptions()), true) ? $row[3] : Redirect::MATCH_EXACT,
            ]);
            if ($this->save($redirect)) {
                $created++;
            } else {
                $skipped++;
                $errors[] = Craft::t('seo-schema', 'Line {n}: {error}', [
                    'n' => $i + 1,
                    'error' => implode(' ', $redirect->getFirstErrors()),
                ]);
            }
        }
        return ['created' => $created, 'skipped' => $skipped, 'errors' => array_slice($errors, 0, 50)];
    }
}
