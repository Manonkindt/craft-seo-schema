<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\services\Audit;
use yii\web\Response;

/**
 * CP screen: SEO audit per site.
 */
class AuditController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requirePermission(Plugin::PERMISSION_AUDIT);
        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $sites = Craft::$app->getSites();
        $handle = $this->request->getQueryParam('site');
        $site = ($handle ? $sites->getSiteByHandle($handle) : null) ?? $sites->getCurrentSite();

        $fresh = (bool)$this->request->getQueryParam('fresh');
        $result = Plugin::getInstance()->audit->run($site, $fresh);

        // Labels in the language of whoever looks, not of whoever filled the cache
        $labels = Audit::issueTypes() + Audit::siteIssueTypes();
        foreach (['top', 'siteIssues'] as $key) {
            foreach ($result[$key] as &$row) {
                $row['label'] = $labels[$row['type']][1] ?? $row['label'];
            }
            unset($row);
        }

        $filter = (string)$this->request->getQueryParam('issue', '');
        $types = Audit::issueTypes();
        $pages = $result['pages'];
        if ($filter !== '' && isset($types[$filter])) {
            $pages = array_values(array_filter($pages, fn($p) => array_key_exists($filter, $p['issues'])));
        } else {
            $filter = '';
            // By default only pages with something to do
            if (!$this->request->getQueryParam('all')) {
                $pages = array_values(array_filter($pages, fn($p) => $p['worst'] !== null || array_diff_key($p['issues'], ['noindex' => 1, 'canonicalElsewhere' => 1])));
            }
        }

        return $this->renderTemplate('seo-schema/_audit/index.twig', [
            'site' => $site,
            'sites' => array_values(array_filter($sites->getEditableSites(), fn($s) => $s->hasUrls)),
            'result' => $result,
            'pages' => array_slice($pages, 0, 500),
            'total' => count($pages),
            'types' => $types,
            'filter' => $filter,
            'showAll' => (bool)$this->request->getQueryParam('all'),
            'crawl' => Plugin::getInstance()->crawler->getRow($site->id),
        ]);
    }

    /**
     * Queues a crawl of the site.
     */
    public function actionCrawl(): Response
    {
        $this->requirePostRequest();
        $site = Craft::$app->getSites()->getSiteById((int)$this->request->getRequiredBodyParam('siteId'));
        if (!$site) {
            throw new \yii\web\BadRequestHttpException('Unknown site');
        }
        $started = Plugin::getInstance()->crawler->start($site);

        return $this->asSuccess(
            $started ? Craft::t('seo-schema', 'The crawl has started. This page updates when it’s done.') : Craft::t('seo-schema', 'A crawl is already running.'),
            [],
            \craft\helpers\UrlHelper::cpUrl('seo-schema/audit', ['site' => $site->handle]),
        );
    }

    /**
     * Progress of the running crawl, for the screen to poll.
     */
    public function actionCrawlStatus(): Response
    {
        $row = Plugin::getInstance()->crawler->getRow((int)$this->request->getRequiredQueryParam('siteId'));
        return $this->asJson([
            'status' => $row['status'] ?? null,
            'progress' => (int)($row['progress'] ?? 0),
            'total' => (int)($row['total'] ?? 0),
            'error' => $row['error'] ?? null,
        ]);
    }
}
