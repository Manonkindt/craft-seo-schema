<?php

namespace manonkindt\seoschema\services;

use Craft;
use craft\helpers\Json;
use manonkindt\seoschema\models\SiteDefaults;
use manonkindt\seoschema\records\SiteDefaultsRecord;
use yii\base\Component;

/**
 * Reads and saves the SEO defaults per site.
 */
class Defaults extends Component
{
    /** @var array<int, SiteDefaults> */
    private array $cache = [];

    public function getForSite(?int $siteId = null): SiteDefaults
    {
        $siteId ??= Craft::$app->getSites()->getCurrentSite()->id;

        if (isset($this->cache[$siteId])) {
            return $this->cache[$siteId];
        }

        $model = new SiteDefaults(['siteId' => $siteId]);
        $record = SiteDefaultsRecord::findOne(['siteId' => $siteId]);
        if ($record) {
            $settings = is_string($record->settings) ? Json::decodeIfJson($record->settings) : $record->settings;
            if (is_array($settings)) {
                $model->setAttributes($settings, false);
            }
        }

        return $this->cache[$siteId] = $model;
    }

    public function save(SiteDefaults $defaults): bool
    {
        if (!$defaults->validate()) {
            return false;
        }

        $record = SiteDefaultsRecord::findOne(['siteId' => $defaults->siteId]) ?? new SiteDefaultsRecord(['siteId' => $defaults->siteId]);
        $record->settings = $defaults->toStorage();
        $saved = $record->save();

        unset($this->cache[$defaults->siteId]);
        \manonkindt\seoschema\Plugin::getInstance()->audit->invalidate();

        return $saved;
    }
}
