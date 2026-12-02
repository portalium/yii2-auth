<?php

use portalium\auth\Module;
use portalium\user\Module as UserModule;
use yii\db\Migration;

class m261202_000002_auth_oauth_legacy_link extends Migration
{
    public function safeUp()
    {
        $table = Module::$tablePrefix . 'oauth_legacy_link';
        $user = UserModule::$tablePrefix . 'user';
        $identity = Module::$tablePrefix . 'oauth_identity';
        $source = Module::$tablePrefix . 'signup_source';

        if ($this->db->getTableSchema($table, true) === null) {
            $options = $this->db->driverName === 'mysql'
                ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci ENGINE=InnoDB'
                : null;
            $this->createTable($table, [
                'id_user' => $this->integer()->notNull(),
                'date_create' => $this->dateTime()->notNull(),
                'PRIMARY KEY ([[id_user]])',
            ], $options);
            $this->addForeignKey('fk-' . $table . '-id_user', $table, 'id_user', $user, 'id_user', 'CASCADE', 'CASCADE');
        }

        $q = [$this->db, 'quoteTableName'];
        $sql = 'INSERT INTO ' . $q($table) . ' ([[id_user]], [[date_create]])'
            . ' SELECT u.[[id_user]], :now FROM ' . $q($user) . ' u'
            . ' WHERE u.[[status]] = 10 AND u.[[is_virtual]] = 0'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $q($identity) . ' i WHERE i.[[id_user]] = u.[[id_user]])'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . $q($table) . ' l WHERE l.[[id_user]] = u.[[id_user]])';
        if ($this->db->getTableSchema($source, true) !== null) {
            $sql .= ' AND NOT EXISTS (SELECT 1 FROM ' . $q($source) . ' s WHERE s.[[id_user]] = u.[[id_user]])';
        }
        $this->execute($sql, [':now' => date('Y-m-d H:i:s')]);

        return true;
    }

    public function safeDown()
    {
        $table = Module::$tablePrefix . 'oauth_legacy_link';
        if ($this->db->getTableSchema($table, true) !== null) {
            $this->dropTable($table);
        }

        return true;
    }
}
