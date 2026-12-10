<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use yii\web\Response;

/**
 * CP screen: import from SEO Fields.
 */
class ImportController extends Controller
{
    public function beforeAction($action): bool
    {
        $this->requireAdmin(false);
        return parent::beforeAction($action);
    }

    public function actionIndex(): Response
    {
        $import = Plugin::getInstance()->seoFieldsImport;

        return $this->renderTemplate('seo-schema/_import/index.twig', [
            'available' => $import->isAvailable(),
            'summary' => $import->isAvailable() ? $import->summary() : null,
            'allowAdminChanges' => Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'seoFieldsInstalled' => Craft::$app->getPlugins()->isPluginInstalled('seo-fields'),
            'result' => Craft::$app->getSession()->getFlash('seoSchemaImportResult'),
        ]);
    }

    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(false);

        $import = Plugin::getInstance()->seoFieldsImport;
        $result = ['fields' => null, 'data' => null];

        if ($this->request->getBodyParam('fields')) {
            $this->requireAdmin(true);
            $result['fields'] = $import->fields();
        }
        if ($this->request->getBodyParam('data')) {
            $result['data'] = $import->data((array)$this->request->getBodyParam('hosts', []));
        }

        Craft::$app->getSession()->setFlash('seoSchemaImportResult', $result);

        return $this->asSuccess(Craft::t('seo-schema', 'Import finished.'), $result, 'seo-schema/import');
    }
}
