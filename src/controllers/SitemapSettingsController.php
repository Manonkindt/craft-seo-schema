<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\services\IndexNow;
use manonkindt\seoschema\services\Sitemap;
use yii\web\Response;

/**
 * CP screen: which sections go in the sitemap, and the robots.txt.
 */
class SitemapSettingsController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin(false);
        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $sitemap = $plugin->sitemap;
        $primary = Craft::$app->getSites()->getPrimarySite();

        $sites = array_filter(Craft::$app->getSites()->getAllSites(), fn($s) => $s->hasUrls);

        return $this->renderTemplate('seo-schema/_sitemap/index.twig', [
            'settings' => $settings,
            'sources' => $sitemap->getSources(),
            'sites' => $sites,
            'sitemapUrls' => array_map(fn($s) => ['site' => $s, 'url' => $sitemap->getIndexUrl($s)], $sites),
            'robotsUrl' => rtrim((string)$primary->getBaseUrl(), '/') . '/robots.txt',
            'robotsPreview' => $sitemap->renderRobots($primary),
            'isProduction' => Craft::$app->env === 'production',
            'environment' => Craft::$app->env,
            'defaultRobots' => Sitemap::defaultRobots(),
            'defaultRobotsNonProduction' => Sitemap::defaultRobotsNonProduction(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'hasStaticRobots' => is_file(Craft::getAlias('@webroot/robots.txt')),
            'hasStaticSitemap' => is_file(Craft::getAlias('@webroot/sitemap.xml')),
            'llmsUrl' => rtrim((string)$primary->getBaseUrl(), '/') . '/llms.txt',
            'indexNowKeyUrl' => $settings->indexNowKey ? rtrim((string)$primary->getBaseUrl(), '/') . '/' . $settings->indexNowKey . '.txt' : null,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);

        $included = (array)$this->request->getBodyParam('included', []);
        $exclude = [];
        foreach (Plugin::getInstance()->sitemap->getSources() as $source) {
            $key = $source['type'] . ':' . $source['uid'];
            if (!in_array($key, $included, true)) {
                $exclude[] = $key;
            }
        }

        $robots = $this->normalizeRobots($this->request->getBodyParam('robotsTxt'), Sitemap::defaultRobots());
        $robotsNonProd = $this->normalizeRobots($this->request->getBodyParam('robotsTxtNonProduction'), Sitemap::defaultRobotsNonProduction());

        // Check the Twig before saving
        foreach (['robotsTxt' => $robots, 'robotsTxtNonProduction' => $robotsNonProd] as $name => $template) {
            if ($template === null) {
                continue;
            }
            try {
                Craft::$app->getView()->renderString($template, ['sitemapUrls' => [], 'siteUrl' => '', 'cpTrigger' => 'admin', 'environment' => 'production', 'isProduction' => true]);
            } catch (\Throwable $e) {
                return $this->asFailure(Craft::t('seo-schema', 'There’s an error in the robots.txt template: {error}', ['error' => $e->getMessage()]));
            }
        }

        $ok = Craft::$app->getPlugins()->savePluginSettings(Plugin::getInstance(), [
            'sitemapEnabled' => (bool)$this->request->getBodyParam('sitemapEnabled'),
            'sitemapImages' => (bool)$this->request->getBodyParam('sitemapImages'),
            'sitemapPageSize' => (int)$this->request->getBodyParam('sitemapPageSize', 1000),
            'sitemapExclude' => $exclude,
            'robotsEnabled' => (bool)$this->request->getBodyParam('robotsEnabled'),
            'robotsTxt' => $robots,
            'robotsTxtNonProduction' => $robotsNonProd,
            'llmsEnabled' => (bool)$this->request->getBodyParam('llmsEnabled'),
            'llmsIntro' => trim((string)$this->request->getBodyParam('llmsIntro')) ?: null,
            'indexNowEnabled' => $indexNow = (bool)$this->request->getBodyParam('indexNowEnabled'),
            'indexNowKey' => Plugin::getInstance()->getSettings()->indexNowKey ?: ($indexNow ? IndexNow::generateKey() : null),
        ]);

        return $ok
            ? $this->asSuccess(Craft::t('seo-schema', 'Settings saved.'))
            : $this->asFailure(Craft::t('seo-schema', 'Couldn’t save the settings.'));
    }

    /**
     * Stores null when the text equals the default, so plugin updates can improve the default.
     */
    private function normalizeRobots(mixed $value, string $default): ?string
    {
        $value = trim(str_replace("\r", '', (string)$value));
        return $value === '' || $value === trim($default) ? null : $value;
    }
}
