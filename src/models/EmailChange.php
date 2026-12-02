<?php

namespace portalium\auth\models;

use yii\db\ActiveRecord;

/**
 * @property int $id_user
 * @property string|null $new_email
 * @property string|null $code_hash
 * @property int|null $code_expires_at
 * @property int|null $last_sent_at
 * @property int|null $window_started_at
 * @property int $sent_count
 * @property int $attempts
 * @property int|null $locked_until
 */
class EmailChange extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%auth_email_change}}';
    }
}
