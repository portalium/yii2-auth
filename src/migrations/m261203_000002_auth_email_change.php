<?php

use portalium\auth\Module;
use portalium\user\Module as UserModule;
use yii\db\Migration;

class m261203_000002_auth_email_change extends Migration
{
    public function safeUp()
    {
        $table = Module::$tablePrefix . 'email_change';
        if ($this->db->getTableSchema($table, true) !== null) {
            return;
        }
        $options = $this->db->driverName === 'mysql'
            ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB'
            : null;
        $this->createTable($table, [
            'id_user' => $this->integer()->notNull(),
            'new_email' => $this->string(255)->null(),
            'code_hash' => $this->string(255)->null(),
            'code_expires_at' => $this->integer()->null(),
            'last_sent_at' => $this->integer()->null(),
            'window_started_at' => $this->integer()->null(),
            'sent_count' => $this->smallInteger()->notNull()->defaultValue(0),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
            'locked_until' => $this->integer()->null(),
            'PRIMARY KEY ([[id_user]])',
        ], $options);
        $this->addForeignKey(
            'fk-' . $table . '-id_user',
            $table,
            'id_user',
            UserModule::$tablePrefix . 'user',
            'id_user',
            'CASCADE',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        $table = Module::$tablePrefix . 'email_change';
        if ($this->db->getTableSchema($table, true) !== null) {
            $this->dropTable($table);
        }
    }
}
