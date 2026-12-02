<?php

namespace portalium\auth\components;

use portalium\auth\Module;
use portalium\user\models\User;
use Yii;

/**
 * Tells the owner that the account's email or phone was changed, so a change made from a stolen session is noticed.
 */
class ContactChangeNotice
{
    public static function send(string $to, User $user, string $change): bool
    {
        if ($to === '') {
            return false;
        }
        try {
            return (bool) Yii::$app->site->mailer->compose()
                ->setFrom([Yii::$app->setting->getValue('email::address') => Yii::$app->setting->getValue('email::displayname')])
                ->setTo($to)
                ->setSubject(Module::t('Your account details were changed'))
                ->setTextBody(Module::t(
                    'Hello {name}, {change} If you did not do this, reset your password right away and contact us.',
                    ['name' => (string) $user->username, 'change' => $change]
                ))
                ->send();
        } catch (\Throwable $e) {
            Yii::error('Contact change notice not delivered: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }
}
