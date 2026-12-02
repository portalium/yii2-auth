<?php

namespace portalium\auth\models;

use portalium\auth\Module;
use portalium\user\models\User;
use yii\db\ActiveRecord;

/**
 * A new account waiting for its sign-up code (SignupVerificationService). The row exists only until the code is
 * confirmed; its presence on a passive account is what AccountStatus reports as "verification_required".
 *
 * @property int $id_user
 * @property string $token_hash sha256 of the verification token given to the client
 * @property int $token_expires_at
 * @property string|null $method sms | email, of the last code sent
 * @property string|null $destination phone (E.164) or email the last code went to
 * @property string|null $code_hash
 * @property int|null $code_expires_at
 * @property int|null $last_sent_at
 * @property int|null $window_started_at
 * @property int $sent_count
 * @property int $attempts
 * @property int|null $locked_until
 * @property string $date_create
 */
class SignupVerification extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%' . Module::$tablePrefix . 'signup_verification}}';
    }

    public function getUser()
    {
        return $this->hasOne(User::class, ['id_user' => 'id_user']);
    }
}
