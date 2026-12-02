<?php

use portalium\site\models\Form;
use portalium\site\Module as SiteModule;
use yii\db\Migration;
use yii\db\Query;

class m261203_000001_auth_register_phone_confirmation extends Migration
{
    public function safeUp()
    {
        $table = SiteModule::$tablePrefix . 'setting';
        if (!(new Query())->from($table)->where(['name' => 'site::verifyPhone'])->exists($this->db)) {
            $this->insert($table, [
                'module' => 'site',
                'name' => 'site::verifyPhone',
                'label' => 'Register Phone Confirmation',
                'value' => '0',
                'type' => Form::TYPE_RADIOLIST,
                'config' => json_encode([1 => 'Phone Confirmation', 0 => 'Disable']),
                'is_preference' => 0,
            ]);
        }
        $this->delete($table, ['name' => 'auth::signup_verification']);
    }

    public function safeDown()
    {
        $table = SiteModule::$tablePrefix . 'setting';
        $this->delete($table, ['name' => 'site::verifyPhone']);
        if (!(new Query())->from($table)->where(['name' => 'auth::signup_verification'])->exists($this->db)) {
            $this->insert($table, [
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
}
