<?php

namespace manonkindt\seoschema\records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property int|null $siteId
 * @property string $sourceUrl
 * @property string $sourceKey
 * @property string $matchType
 * @property string|null $destinationUrl
 * @property int|null $destinationElementId
 * @property int $statusCode
 * @property bool $enabled
 * @property int $hits
 * @property string|null $lastHit
 * @property string|null $note
 * @property bool $automatic
 */
class RedirectRecord extends ActiveRecord
{
    public const TABLE = '{{%seoschema_redirects}}';

    public static function tableName(): string
    {
        return self::TABLE;
    }
}
