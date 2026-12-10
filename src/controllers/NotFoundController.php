<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\db\Query;
use craft\helpers\Db;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\records\NotFoundRecord;
use yii\web\Response;

class NotFoundController extends Controller
{
    public const PAGE_SIZE = 50;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_NOT_FOUND);
        return true;
    }

    public function actionIndex(): Response
    {
        $search = trim((string)$this->request->getQueryParam('q', ''));
        $show = $this->request->getQueryParam('show', 'open');
        $siteFilter = $this->request->getQueryParam('site');
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $sort = $this->request->getQueryParam('sort', 'hits');

        $query = (new Query())->from(NotFoundRecord::TABLE);
        $query->andWhere(['ignored' => $show === 'ignored']);
        if ($search !== '') {
            $query->andWhere(['or', ['like', 'url', $search], ['like', 'referrer', $search]]);
        }
        if ($siteFilter) {
            $query->andWhere(['siteId' => (int)$siteFilter]);
        }
        $total = (int)(clone $query)->count();
        $rows = $query
            ->orderBy($sort === 'lastHit' ? ['lastHit' => SORT_DESC] : ['hits' => SORT_DESC, 'lastHit' => SORT_DESC])
            ->offset(($page - 1) * self::PAGE_SIZE)
            ->limit(self::PAGE_SIZE)
            ->all();

        $counts = (new Query())->from(NotFoundRecord::TABLE)->select(['ignored', 'COUNT(*) AS c'])->groupBy('ignored')->pairs();

        return $this->renderTemplate('seo-schema/_404s/index.twig', [
            'rows' => $rows,
            'search' => $search,
            'show' => $show,
            'siteFilter' => $siteFilter,
            'sort' => $sort,
            'page' => $page,
            'total' => $total,
            'pageCount' => max(1, (int)ceil($total / self::PAGE_SIZE)),
            'openCount' => (int)($counts[0] ?? 0),
            'ignoredCount' => (int)($counts[1] ?? 0),
            'sites' => Craft::$app->getSites()->getAllSites(),
            'canRedirect' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_REDIRECTS),
        ]);
    }

    public function actionIgnore(): ?Response
    {
        $this->requirePostRequest();
        $ids = $this->ids();
        $ignore = (bool)$this->request->getBodyParam('ignore', true);
        Db::update(NotFoundRecord::TABLE, ['ignored' => $ignore], ['id' => $ids]);
        return $this->asSuccess($ignore ? Craft::t('seo-schema', 'Hidden from the list.') : Craft::t('seo-schema', 'Back in the list.'));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $count = Db::delete(NotFoundRecord::TABLE, ['id' => $this->ids()]);
        return $this->asSuccess(Craft::t('seo-schema', '{n, plural, =1{1 URL deleted.} other{# URLs deleted.}}', ['n' => $count]));
    }

    public function actionClear(): ?Response
    {
        $this->requirePostRequest();
        $show = $this->request->getBodyParam('show', 'open');
        $count = Db::delete(NotFoundRecord::TABLE, ['ignored' => $show === 'ignored']);
        return $this->asSuccess(Craft::t('seo-schema', '{n, plural, =1{1 URL deleted.} other{# URLs deleted.}}', ['n' => $count]));
    }

    private function ids(): array
    {
        return array_filter(array_map('intval', (array)$this->request->getBodyParam('ids', [$this->request->getBodyParam('id')])));
    }
}
