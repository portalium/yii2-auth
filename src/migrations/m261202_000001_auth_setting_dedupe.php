<?php

use yii\db\Migration;
use portalium\site\Module as SiteModule;

class m261202_000001_auth_setting_dedupe extends Migration
{
    public function safeUp()
    {
        $table = $this->db->quoteTableName(SiteModule::$tablePrefix . 'setting');
        if ($this->db->getTableSchema(SiteModule::$tablePrefix . 'setting', true) === null) {
            return;
        }

        $this->execute(
            "DELETE newer FROM {$table} newer"
            . " JOIN {$table} older ON older.name = newer.name AND older.id < newer.id"
            . " WHERE newer.module = 'auth' AND newer.name LIKE 'auth::%'"
        );
    }

    public function safeDown()
    {
        return true;
    }
}
