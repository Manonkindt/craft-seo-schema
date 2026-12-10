<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Public sitemap.xml, sitemap pages and robots.txt.
 */
class SitemapController extends Controller
{
    protected array|int|bool $allowAnonymous = true;

    public function actionIndex(): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        return $this->xml(Plugin::getInstance()->sitemap->renderIndex($site));
    }

    public function actionPage(string $type, string $handle, int $page): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $sitemap = Plugin::getInstance()->sitemap;
        $source = $sitemap->getSource($type, $handle, $site->id);
        $xml = $source && $page > 0 ? $sitemap->renderPage($site, $source, $page) : null;
        if ($xml === null) {
            throw new NotFoundHttpException('Sitemap not found');
        }
        return $this->xml($xml);
    }

    public function actionRobots(): Response
    {
        $site = Craft::$app->getSites()->getCurrentSite();
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->data = Plugin::getInstance()->sitemap->renderRobots($site, $this->request->getHostName());
        return $response;
    }

    private function xml(string $xml): Response
    {
        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->getHeaders()
            ->set('Content-Type', 'application/xml; charset=UTF-8')
            ->set('X-Robots-Tag', 'noindex, follow');
        $response->data = $xml;
        return $response;
    }
}
