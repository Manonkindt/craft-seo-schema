<?php

namespace manonkindt\seoschema\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int $siteId
 * @property string $url
 * @property string $urlHash
 * @property string|null $referrer
 * @property int $hits
 * @property string $lastHit
 * @property bool $ignored
 */
class NotFoundRecord extends ActiveRecord
{
    public const TABLE = '{{%seoschema_404s}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
