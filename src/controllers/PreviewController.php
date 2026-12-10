<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\elements\Asset;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use yii\web\Response;

/**
 * Small helpers for the live preview in the SEO field.
 */
class PreviewController extends Controller
{
    /**
     * Returns the social sharing URL of an image the editor just picked.
     */
    public function actionImage(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $assetId = (int)$request->getRequiredQueryParam('assetId');
        $siteId = $request->getQueryParam('siteId');

        $asset = Asset::find()->id($assetId)->siteId($siteId ?: null)->status(null)->one();
        if (!$asset || !Craft::$app->getElements()->canView($asset)) {
            return $this->asJson(['url' => null]);
        }

        return $this->asJson(['url' => Plugin::getInstance()->meta->getImageUrl($asset)]);
    }

    /**
     * Rebuilds the schema.org preview with the values the editor is typing.
     */
    public function actionSchema(): Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $request = Craft::$app->getRequest();
        $elementId = (int)$request->getRequiredBodyParam('elementId');
        $siteId = (int)$request->getRequiredBodyParam('siteId');

        $element = \craft\elements\Entry::find()
            ->id($elementId)
            ->siteId($siteId)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->status(null)
            ->one();
        if (!$element || !Craft::$app->getElements()->canView($element)) {
            return $this->asJson(['json' => '', 'missing' => []]);
        }

        $plugin = Plugin::getInstance();
        $data = $plugin->meta->getData($element);
        $mapping = $plugin->schema->getMapping($element);
        $input = \manonkindt\seoschema\models\SeoData::fromArray(['schema' => [
            'values' => (array)$request->getBodyParam('values', []),
            'disabled' => (bool)$request->getBodyParam('disabled'),
        ]]);

        if (!$mapping || !empty($input->schema['disabled'])) {
            return $this->asJson(['json' => '', 'missing' => []]);
        }

        $node = $plugin->schema->mainEntity($element, $data, $input->schema['values'] ?? []);
        return $this->asJson([
            'json' => $node ? $plugin->schema->toJson([$node], false) : '',
            'missing' => $node ? $plugin->schema->missingRequired($mapping['type'], $node) : [],
        ]);
    }
}
