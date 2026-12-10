<?php

namespace manonkindt\seoschema\controllers;

use Craft;
use craft\web\Controller;
use manonkindt\seoschema\Plugin;
use manonkindt\seoschema\schema\Catalog;
use manonkindt\seoschema\services\Schema;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Admin screens to map entry types to schema.org types.
 * Mappings live in the plugin settings, so in project config.
 */
class SchemaController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requireAdmin(false);
        return true;
    }

    public function actionIndex(): Response
    {
        $rows = [];
        $schema = Plugin::getInstance()->schema;
        foreach (Craft::$app->getEntries()->getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                $mapping = $schema->getMappingByEntryType($entryType->uid);
                $rows[] = [
                    'section' => $section,
                    'entryType' => $entryType,
                    'type' => $mapping['type'] ?? null,
                    'typeLabel' => $mapping ? Catalog::type($mapping['type'])['label'] : null,
                    'count' => $mapping ? count($mapping['values']) : 0,
                ];
            }
        }

        return $this->renderTemplate('seo-schema/_schema/index.twig', [
            'rows' => $rows,
            'settings' => Plugin::getInstance()->getSettings(),
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionEdit(string $entryTypeUid): Response
    {
        $entryType = Craft::$app->getEntries()->getEntryTypeByUid($entryTypeUid);
        if (!$entryType) {
            throw new NotFoundHttpException('Entry type not found');
        }

        $mapping = Plugin::getInstance()->schema->getMappingByEntryType($entryTypeUid);
        $type = $this->request->getQueryParam('type', $mapping['type'] ?? null);
        $type = Catalog::type($type) ? $type : null;

        // A newly picked type starts from the suggested templates.
        $values = ($mapping && $mapping['type'] === $type) ? $mapping['values'] : [];
        if ($type && !$values) {
            foreach (Catalog::type($type)['properties'] as $path => $prop) {
                if (!empty($prop['default'])) {
                    $values[$path] = $prop['default'];
                }
            }
        }

        $fields = [];
        foreach ($entryType->getFieldLayout()->getCustomFields() as $field) {
            $fields[] = ['handle' => $field->handle, 'name' => $field->name, 'type' => $field::displayName()];
        }

        return $this->renderTemplate('seo-schema/_schema/edit.twig', [
            'entryType' => $entryType,
            'type' => $type,
            'typeDef' => $type ? Catalog::type($type) : null,
            'typeOptions' => ['' => Craft::t('seo-schema', 'No schema')] + Catalog::typeOptions(),
            'values' => $values,
            'fields' => $fields,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);

        $entryTypeUid = $this->request->getRequiredBodyParam('entryTypeUid');
        if (!Craft::$app->getEntries()->getEntryTypeByUid($entryTypeUid)) {
            throw new NotFoundHttpException('Entry type not found');
        }

        $type = $this->request->getBodyParam('type');
        $plugin = Plugin::getInstance();
        $mappings = $plugin->getSettings()->schemaMappings;

        if (!$type || !Catalog::type($type)) {
            unset($mappings[$entryTypeUid]);
        } else {
            $allowed = Catalog::type($type)['properties'];
            $values = array_intersect_key((array)$this->request->getBodyParam('values', []), $allowed);
            $mappings[$entryTypeUid] = ['type' => $type, 'values' => Schema::packValues($values)];
        }

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, ['schemaMappings' => $mappings])) {
            return $this->asFailure(Craft::t('seo-schema', 'Couldn’t save the schema mapping.'));
        }

        return $this->asSuccess(Craft::t('seo-schema', 'Schema mapping saved.'));
    }

    public function actionSaveSettings(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin(true);

        $plugin = Plugin::getInstance();
        $ok = Craft::$app->getPlugins()->savePluginSettings($plugin, [
            'schemaEnabled' => (bool)$this->request->getBodyParam('schemaEnabled'),
            'breadcrumbs' => (bool)$this->request->getBodyParam('breadcrumbs'),
        ]);

        return $ok
            ? $this->asSuccess(Craft::t('seo-schema', 'Settings saved.'))
            : $this->asFailure(Craft::t('seo-schema', 'Couldn’t save the settings.'));
    }
}
