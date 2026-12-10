<?php

namespace manonkindt\seoschema\migrations;

use craft\db\Migration;
use craft\db\Table;
use manonkindt\seoschema\records\SiteDefaultsRecord;

class Install extends Migration
{
    public function safeUp(): bool
    {
        if (!$this->db->tableExists(SiteDefaultsRecord::TABLE)) {
            $this->createTable(SiteDefaultsRecord::TABLE, [
                'id' => $this->primaryKey(),
                'siteId' => $this->integer()->notNull(),
                'settings' => $this->json(),
                'dateCreated' => $this->dateTime()->notNull(),
                'dateUpdated' => $this->dateTime()->notNull(),
                'uid' => $this->uid(),
            ]);
            $this->createIndex(null, SiteDefaultsRecord::TABLE, ['siteId'], true);
            $this->addForeignKey(null, SiteDefaultsRecord::TABLE, ['siteId'], Table::SITES, ['id'], 'CASCADE', null);
        }

        Tables::createRedirects($this);
        Tables::createNotFound($this);
        Tables::createCrawls($this);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%seoschema_crawls}}');
        $this->dropTableIfExists(\manonkindt\seoschema\records\NotFoundRecord::TABLE);
        $this->dropTableIfExists(\manonkindt\seoschema\records\RedirectRecord::TABLE);
        $this->dropTableIfExists(SiteDefaultsRecord::TABLE);
        return true;
    }
}
