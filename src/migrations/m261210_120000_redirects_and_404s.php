<?php

namespace manonkindt\seoschema\migrations;

use craft\db\Migration;
use manonkindt\seoschema\records\NotFoundRecord;
use manonkindt\seoschema\records\RedirectRecord;

class m261210_120000_redirects_and_404s extends Migration
{
    public function safeUp(): bool
    {
        Tables::createRedirects($this);
        Tables::createNotFound($this);
        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(NotFoundRecord::TABLE);
        $this->dropTableIfExists(RedirectRecord::TABLE);
        return true;
    }
}
