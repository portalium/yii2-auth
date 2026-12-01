<?php

use yii\db\Migration;
use portalium\user\Module as UserModule;

class m261025_000001_auth_sms_verification extends Migration
{
    private const TABLE = '{{%auth_sms_verification}}';
    private const FOREIGN_KEY = 'fk-auth_sms_verification-user_user-id_user';

    public function safeUp()
    {
        if ($this->db->getTableSchema(self::TABLE, true) !== null) {
            return;
        }

        $this->createTable(self::TABLE, [
            'id_user' => $this->integer()->notNull(),
            'active_phone' => $this->string(16)->null(),
            'active_code_hash' => $this->string(255)->null(),
            'active_expires_at' => $this->integer()->null(),
            'pending_phone' => $this->string(16)->null(),
            'pending_code_hash' => $this->string(255)->null(),
            'pending_expires_at' => $this->integer()->null(),
            'last_sent_at' => $this->integer()->notNull(),
            'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
            'locked_until' => $this->integer()->null(),
            'window_started_at' => $this->integer()->null(),
            'sent_count' => $this->smallInteger()->notNull()->defaultValue(0),
        ], $this->db->driverName === 'mysql' ? 'ENGINE=InnoDB' : null);
        $this->addPrimaryKey('pk-auth_sms_verification-id_user', self::TABLE, 'id_user');
        $this->addForeignKey(
            self::FOREIGN_KEY,
            self::TABLE,
            'id_user',
            '{{%' . UserModule::$tablePrefix . 'user}}',
            'id_user',
            'CASCADE',
            'CASCADE'
        );
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema(self::TABLE, true) === null) {
            return;
        }

        $this->dropForeignKey(self::FOREIGN_KEY, self::TABLE);
        $this->dropTable(self::TABLE);
    }
}
