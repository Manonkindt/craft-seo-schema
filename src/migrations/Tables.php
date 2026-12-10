<?php

namespace manonkindt\seoschema\migrations;

use craft\db\Migration;
use craft\db\Table;
use manonkindt\seoschema\records\NotFoundRecord;
use manonkindt\seoschema\records\RedirectRecord;

/**
 * Table definitions shared by Install and the update migrations.
 */
class Tables
{
    public static function createRedirects(Migration $m): void
    {
        if ($m->db->tableExists(RedirectRecord::TABLE)) {
            return;
        }
        $m->createTable(RedirectRecord::TABLE, [
            'id' => $m->primaryKey(),
            'siteId' => $m->integer()->null(),
            'sourceUrl' => $m->string(500)->notNull(),
            // Normalised source (lowercase, no trailing slash) for fast exact lookups
            'sourceKey' => $m->string(500)->notNull(),
            'matchType' => $m->string(10)->notNull()->defaultValue('exact'),
            'destinationUrl' => $m->string(500)->null(),
            'destinationElementId' => $m->integer()->null(),
            'statusCode' => $m->smallInteger()->notNull()->defaultValue(301),
            'enabled' => $m->boolean()->notNull()->defaultValue(true),
            'hits' => $m->integer()->notNull()->defaultValue(0),
            'lastHit' => $m->dateTime()->null(),
            'note' => $m->string(255)->null(),
            'automatic' => $m->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $m->dateTime()->notNull(),
            'dateUpdated' => $m->dateTime()->notNull(),
            'uid' => $m->uid(),
        ]);
        $m->createIndex(null, RedirectRecord::TABLE, ['sourceKey'], false);
        $m->createIndex(null, RedirectRecord::TABLE, ['matchType', 'enabled'], false);
        $m->addForeignKey(null, RedirectRecord::TABLE, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
        $m->addForeignKey(null, RedirectRecord::TABLE, ['destinationElementId'], Table::ELEMENTS, ['id'], 'SET NULL', null);
    }

    public static function createNotFound(Migration $m): void
    {
        if ($m->db->tableExists(NotFoundRecord::TABLE)) {
            return;
        }
        $m->createTable(NotFoundRecord::TABLE, [
            'id' => $m->primaryKey(),
            'siteId' => $m->integer()->notNull(),
            'url' => $m->string(1000)->notNull(),
            'urlHash' => $m->char(40)->notNull(),
            'referrer' => $m->string(1000)->null(),
            'hits' => $m->integer()->notNull()->defaultValue(1),
            'lastHit' => $m->dateTime()->notNull(),
            'ignored' => $m->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $m->dateTime()->notNull(),
            'dateUpdated' => $m->dateTime()->notNull(),
            'uid' => $m->uid(),
        ]);
        $m->createIndex(null, NotFoundRecord::TABLE, ['siteId', 'urlHash'], true);
        $m->createIndex(null, NotFoundRecord::TABLE, ['lastHit'], false);
        $m->addForeignKey(null, NotFoundRecord::TABLE, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
    }
}
