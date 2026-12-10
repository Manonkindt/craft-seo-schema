<?php

namespace manonkindt\seoschema\migrations;

use craft\db\Migration;

class m261210_180000_crawls extends Migration
{
    public function safeUp(): bool
    {
        Tables::createCrawls($this);
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists('{{%seoschema_crawls}}');
        return true;
    }
}
