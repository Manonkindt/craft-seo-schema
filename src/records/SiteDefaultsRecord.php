<?php

namespace manonkindt\seoschema\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $siteId
 * @property string|array $settings
 */
class SiteDefaultsRecord extends ActiveRecord
{
    public const TABLE = '{{%seoschema_defaults}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
