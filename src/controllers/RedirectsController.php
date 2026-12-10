<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\db\Query;
use craft\elements\Entry;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use craft\web\UploadedFile;
use manonkindt\seoschema\models\Redirect;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\records\RedirectRecord;
use yii\web\NotFoundHttpException;
use yii\web\Response;

class RedirectsController extends Controller
{
    public const PAGE_SIZE = 50;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Plugin::PERMISSION_REDIRECTS);
        return true;
    }

    public function actionIndex(): Response
    {
        $search = trim((string)$this->request->getQueryParam('q', ''));
        $siteFilter = $this->request->getQueryParam('site');
        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $sort = $this->request->getQueryParam('sort', 'newest');

        $query = $this->filteredQuery($search, $siteFilter);
        $total = (int)(clone $query)->count();
        $order = match ($sort) {
            'hits' => ['hits' => SORT_DESC, 'id' => SORT_DESC],
            'lastHit' => ['lastHit' => SORT_DESC, 'id' => SORT_DESC],
            'source' => ['sourceUrl' => SORT_ASC],
            default => ['id' => SORT_DESC],
        };
        $rows = $query->orderBy($order)->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->all();
        $service = Plugin::getInstance()->redirects;

        return $this->renderTemplate('seo-schema/_redirects/index.twig', [
            'redirects' => array_map(fn($row) => $service->createModel($row), $rows),
            'search' => $search,
            'siteFilter' => $siteFilter,
            'sort' => $sort,
            'page' => $page,
            'total' => $total,
            'pageCount' => max(1, (int)ceil($total / self::PAGE_SIZE)),
            'sites' => Craft::$app->getSites()->getAllSites(),
        ]);
    }

    private function filteredQuery(string $search, mixed $siteFilter): Query
    {
        $query = (new Query())->from(RedirectRecord::TABLE);
        if ($search !== '') {
            $query->andWhere(['or',
                ['like', 'sourceUrl', $search],
                ['like', 'destinationUrl', $search],
                ['like', 'note', $search],
            ]);
        }
        if ($siteFilter === 'all') {
            $query->andWhere(['siteId' => null]);
        } elseif ($siteFilter) {
            $query->andWhere(['siteId' => (int)$siteFilter]);
        }
        return $query;
    }

    public function actionEdit(?int $redirectId = null, ?Redirect $redirect = null): Response
    {
        if (!$redirect) {
            if ($redirectId) {
                $redirect = Plugin::getInstance()->redirects->getById($redirectId);
                if (!$redirect) {
                    throw new NotFoundHttpException('Redirect not found');
                }
            } else {
                // Prefilled from the 404 list
                $redirect = new Redirect([
                    'sourceUrl' => (string)$this->request->getQueryParam('source', ''),
                    'siteId' => $this->request->getQueryParam('siteId') ? (int)$this->request->getQueryParam('siteId') : null,
                ]);
            }
        }

        $siteOptions = ['' => Craft::t('seo-schema', 'All sites')];
        foreach (Craft::$app->getSites()->getAllSites() as $site) {
            $siteOptions[$site->id] = $site->getName();
        }

        return $this->renderTemplate('seo-schema/_redirects/edit.twig', [
            'redirect' => $redirect,
            'isNew' => !$redirect->id,
            'siteOptions' => $siteOptions,
            'destinationElement' => $redirect->getDestinationElement(),
            'destinationType' => $redirect->destinationElementId ? 'entry' : 'url',
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $id = $this->request->getBodyParam('redirectId');
        $service = Plugin::getInstance()->redirects;

        $redirect = $id ? $service->getById((int)$id) : new Redirect();
        if (!$redirect) {
            throw new NotFoundHttpException('Redirect not found');
        }

        $redirect->siteId = $this->request->getBodyParam('siteId') ? (int)$this->request->getBodyParam('siteId') : null;
        $redirect->sourceUrl = (string)$this->request->getBodyParam('sourceUrl', '');
        $redirect->matchType = (string)$this->request->getBodyParam('matchType', Redirect::MATCH_EXACT);
        $redirect->statusCode = (int)$this->request->getBodyParam('statusCode', 301);
        $redirect->enabled = (bool)$this->request->getBodyParam('enabled', true);
        $redirect->note = $this->request->getBodyParam('note') ?: null;

        if ($this->request->getBodyParam('destinationType') === 'entry') {
            $elementId = $this->request->getBodyParam('destinationElementId');
            $elementId = is_array($elementId) ? reset($elementId) : $elementId;
            $redirect->destinationElementId = $elementId ? (int)$elementId : null;
            $redirect->destinationUrl = null;
        } else {
            $redirect->destinationElementId = null;
            $redirect->destinationUrl = $this->request->getBodyParam('destinationUrl') ?: null;
        }

        if (!$service->save($redirect)) {
            return $this->asModelFailure($redirect, Craft::t('seo-schema', 'Couldn’t save the redirect.'), 'redirect');
        }

        return $this->asModelSuccess($redirect, Craft::t('seo-schema', 'Redirect saved.'));
    }

    public function actionDelete(): ?Response
    {
        $this->requirePostRequest();
        $ids = array_filter(array_map('intval', (array)$this->request->getBodyParam('ids', [$this->request->getBodyParam('id')])));
        if (!$ids) {
            return $this->asFailure(Craft::t('seo-schema', 'Nothing selected.'));
        }
        $count = Plugin::getInstance()->redirects->delete($ids);
        return $this->asSuccess(Craft::t('seo-schema', '{n, plural, =1{1 redirect deleted.} other{# redirects deleted.}}', ['n' => $count]));
    }

    public function actionExport(): Response
    {
        $service = Plugin::getInstance()->redirects;
        $rows = (new Query())->from(RedirectRecord::TABLE)->orderBy(['id' => SORT_ASC])->all();

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['source', 'destination', 'statusCode', 'matchType', 'site', 'enabled', 'hits', 'lastHit', 'note']);
        foreach ($rows as $row) {
            $redirect = $service->createModel($row);
            $site = $redirect->siteId ? Craft::$app->getSites()->getSiteById($redirect->siteId) : null;
            fputcsv($handle, [
                $redirect->sourceUrl,
                $redirect->statusCode === 410 ? '' : $redirect->getDestinationLabel(),
                $redirect->statusCode,
                $redirect->matchType,
                $site?->handle ?? '*',
                $redirect->enabled ? 1 : 0,
                $redirect->hits,
                $redirect->lastHit?->format('Y-m-d H:i'),
                $redirect->note,
            ]);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return $this->response->sendContentAsFile("\u{FEFF}" . $csv, 'redirects-' . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    public function actionImport(): ?Response
    {
        $this->requirePostRequest();
        $file = UploadedFile::getInstanceByName('file');
        if (!$file || $file->getHasError()) {
            return $this->asFailure(Craft::t('seo-schema', 'Choose a CSV file.'));
        }

        $content = file_get_contents($file->tempName);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', (string)$content);
        $firstLine = strtok($content, "\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        $siteId = $this->request->getBodyParam('siteId') ? (int)$this->request->getBodyParam('siteId') : null;
        $result = Plugin::getInstance()->redirects->import($rows, $siteId);

        $message = Craft::t('seo-schema', '{created} redirects imported, {skipped} skipped.', ['created' => $result['created'], 'skipped' => $result['skipped']]);
        if ($result['errors']) {
            if ($this->request->getAcceptsJson()) {
                return $this->asJson(['message' => $message, 'errors' => $result['errors']]);
            }
            Craft::$app->getSession()->setError($message . ' ' . implode(' · ', array_slice($result['errors'], 0, 5)));
            return $this->redirect(UrlHelper::cpUrl('seo-schema/redirects'));
        }
        return $this->asSuccess($message, [], UrlHelper::cpUrl('seo-schema/redirects'));
    }
}
