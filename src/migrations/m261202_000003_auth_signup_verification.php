<?php

use portalium\auth\Module;
use portalium\site\models\Form;
use portalium\site\Module as SiteModule;
use portalium\user\Module as UserModule;
use yii\db\Migration;
use yii\db\Query;

class m261202_000003_auth_signup_verification extends Migration
{
    public function safeUp()
    {
        $table = Module::$tablePrefix . 'signup_verification';
        if ($this->db->getTableSchema($table, true) === null) {
            $options = $this->db->driverName === 'mysql'
                ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB'
                : null;
            $this->createTable($table, [
                'id_user' => $this->integer()->notNull(),
                'token_hash' => $this->string(64)->notNull(),
                'token_expires_at' => $this->integer()->notNull(),
                'method' => $this->string(8)->null(),
                'destination' => $this->string(255)->null(),
                'code_hash' => $this->string(255)->null(),
                'code_expires_at' => $this->integer()->null(),
                'last_sent_at' => $this->integer()->null(),
                'window_started_at' => $this->integer()->null(),
                'sent_count' => $this->smallInteger()->notNull()->defaultValue(0),
                'attempts' => $this->smallInteger()->notNull()->defaultValue(0),
                'locked_until' => $this->integer()->null(),
                'date_create' => $this->dateTime()->notNull(),
                'PRIMARY KEY ([[id_user]])',
            ], $options);
            $this->createIndex('uq-' . $table . '-token_hash', $table, 'token_hash', true);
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

        $settings = SiteModule::$tablePrefix . 'setting';
        if (!(new Query())->from($settings)->where(['name' => 'auth::signup_verification'])->exists($this->db)) {
            $this->insert($settings, [
                'module' => 'auth',
                'name' => 'auth::signup_verification',
                'label' => 'Sign-up Verification (SMS or email code, API sign-up)',
                'value' => '0',
                'type' => Form::TYPE_RADIOLIST,
                'config' => json_encode([1 => 'Required', 0 => 'Off']),
                'is_preference' => 0,
            ]);
        }
    }

    public function safeDown()
    {
        $this->delete(SiteModule::$tablePrefix . 'setting', ['name' => 'auth::signup_verification']);
        $table = Module::$tablePrefix . 'signup_verification';
        if ($this->db->getTableSchema($table, true) !== null) {
            $this->dropTable($table);
        }
    }
}
