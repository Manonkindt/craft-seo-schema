<?php

namespace manonkindt\seoschema\fields;

use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\Asset;
use craft\fields\Assets;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use manonkindt\seoschema\models\SeoData;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\schema\Catalog;
use manonkindt\seoschema\web\assets\field\FieldAsset;
use yii\db\Schema;

/**
 * SEO field: meta title & description, social sharing and robots settings,
 * with a live Google and social preview.
 */
class SeoField extends Field
{
    /** Comma-separated field handles to take the description from when empty. */
    public string $descriptionFallbackFields = '';

    /** Comma-separated asset field handles to take the sharing image from when empty. */
    public string $imageFallbackFields = '';

    public bool $showSocial = true;
    public bool $showAdvanced = true;
    public bool $showSchema = true;

    /** SEO usually differs per language, so translate per site by default. */
    public string $translationMethod = self::TRANSLATION_METHOD_SITE;

    public static function displayName(): string
    {
        return 'SEO';
    }

    public static function icon(): string
    {
        return 'magnifying-glass';
    }

    public static function dbType(): array|string|null
    {
        return Schema::TYPE_JSON;
    }

    public static function phpType(): string
    {
        return SeoData::class;
    }

    public function useFieldset(): bool
    {
        return true;
    }

    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['descriptionFallbackFields', 'imageFallbackFields'], 'match', 'pattern' => '/^[A-Za-z0-9_,\s]*$/'];
        $rules[] = [['showSocial', 'showAdvanced', 'showSchema'], 'boolean'];
        return $rules;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): mixed
    {
        if ($value instanceof SeoData) {
            $data = $value;
        } else {
            if (is_string($value)) {
                $value = Json::decodeIfJson($value);
            }
            $data = SeoData::fromArray(is_array($value) ? $value : []);
        }

        $data->setContext($element, $this);
        return $data;
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $value instanceof SeoData ? $value->toStorage() : $value;
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return !$value instanceof SeoData || $value->isEmpty();
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if (!$value instanceof SeoData) {
            return '';
        }
        return implode(' ', array_filter([$value->metaTitle, $value->metaDescription]));
    }

    public function getSettingsHtml(): ?string
    {
        $textFields = [];
        $assetFields = [];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof self) {
                continue;
            }
            if ($field instanceof Assets) {
                $assetFields[] = $field->handle;
            } elseif (
                $field instanceof \craft\fields\PlainText ||
                str_contains(get_class($field), 'ckeditor') ||
                str_contains(get_class($field), 'redactor')
            ) {
                $textFields[] = $field->handle;
            }
        }

        return Craft::$app->getView()->renderTemplate('seo-schema/_field/settings.twig', [
            'field' => $this,
            'textFields' => $textFields,
            'assetFields' => $assetFields,
        ]);
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        /** @var SeoData $value */
        if (!$value instanceof SeoData) {
            $value = $this->normalizeValue(null, $element);
        }

        $view = Craft::$app->getView();
        $view->registerAssetBundle(FieldAsset::class);

        $id = $this->getInputId();
        $plugin = Plugin::getInstance();
        $defaults = $value->getDefaults();
        $site = $element?->getSite() ?? Craft::$app->getSites()->getCurrentSite();

        $fallbackImage = $value->getFallbackImage();
        $ogImage = $value->ogImageId ? Asset::find()->id($value->ogImageId)->siteId($site->id)->status(null)->one() : null;

        $previewConfig = [
            'id' => $view->namespaceInputId($id),
            'siteName' => $defaults->getSiteName(),
            'titleTemplate' => $defaults->titleTemplate,
            'homepageTitle' => $defaults->homepageTitle,
            'isHomepage' => $value->isHomepage(),
            'elementTitle' => trim((string)($element->title ?? '')),
            'fallbackDescription' => $value->getFallbackDescription(),
            'url' => $element?->getUrl() ?? $site->getBaseUrl() ?? UrlHelper::siteUrl(),
            'fallbackImageUrl' => $fallbackImage ? $plugin->meta->getImageUrl($fallbackImage) : null,
            'imageUrl' => $ogImage ? $plugin->meta->getImageUrl($ogImage) : null,
            'imageAction' => 'seo-schema/preview/image',
            'siteId' => $site->id,
            't' => [
                'chars' => Craft::t('seo-schema', '{n} characters'),
                'tooShort' => Craft::t('seo-schema', 'Rather short'),
                'good' => Craft::t('seo-schema', 'Good length'),
                'tooLong' => Craft::t('seo-schema', 'Too long: Google will cut this off'),
                'empty' => Craft::t('seo-schema', 'Empty: the fallback is used'),
                'noImage' => Craft::t('seo-schema', 'No image'),
                'from' => Craft::t('seo-schema', 'From {host}'),
            ],
        ];

        // schema.org tab
        $schemaTab = null;
        $mapping = $this->showSchema && $element ? $plugin->schema->getMapping($element) : null;
        if ($mapping) {
            $typeDef = Catalog::type($mapping['type']);
            $placeholders = $plugin->schema->placeholders($element, $value);
            $errors = Craft::$app->getUser()->getIsAdmin() ? $plugin->schema->getErrors() : [];
            $node = $plugin->schema->mainEntity($element, $value);
            $pageUrl = $element->getUrl();
            $schemaTab = [
                'type' => $mapping['type'],
                'typeDef' => $typeDef,
                'placeholders' => $placeholders,
                'values' => $value->schema['values'] ?? [],
                'disabled' => !empty($value->schema['disabled']),
                'errors' => $errors,
                'json' => $node ? $plugin->schema->toJson([$node], false) : '',
                'missing' => $node ? $plugin->schema->missingRequired($mapping['type'], $node) : [],
                'testUrl' => $pageUrl ? 'https://search.google.com/test/rich-results?url=' . rawurlencode($pageUrl) : null,
                'isAdmin' => Craft::$app->getUser()->getIsAdmin(),
                'mappingUrl' => UrlHelper::cpUrl('seo-schema/schema/' . $element->getType()->uid),
            ];
            $previewConfig['schema'] = [
                'action' => 'seo-schema/preview/schema',
                'elementId' => $element->id,
                'siteId' => $element->siteId,
            ];
            $previewConfig['t']['missing'] = Craft::t('seo-schema', 'Google requires: {list}');
            $previewConfig['t']['schemaOk'] = Craft::t('seo-schema', 'All required information is there.');
        }

        $view->registerJs('new SeoSchema.Field(' . Json::encode($previewConfig) . ');');

        return $view->renderTemplate('seo-schema/_field/input.twig', [
            'id' => $id,
            'name' => $this->handle,
            'field' => $this,
            'value' => $value,
            'element' => $element,
            'defaults' => $defaults,
            'ogImage' => $ogImage,
            'fallbackImage' => $fallbackImage,
            'preview' => $previewConfig,
            'schemaTab' => $schemaTab,
        ]);
    }
}
