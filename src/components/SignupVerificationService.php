<?php

namespace portalium\auth\components;

use portalium\auth\Module;
use portalium\auth\models\SignupVerification;
use portalium\auth\models\VerifyEmailForm;
use portalium\user\models\User;
use Yii;
use yii\db\AfterSaveEvent;
use yii\db\IntegrityException;
use yii\db\Transaction;
use yii\web\NotFoundHttpException;

/**
 * API sign-up verification by one-time codes. site::verifyEmail (Register Confirmation) and site::verifyPhone (Register
 * Phone Confirmation) decide which channels are required; with both on the user confirms both before the account opens.
 *
 * Limits match SmsVerificationService. A phone that belongs to another account gets the normal answer but no SMS
 * (no account enumeration); such a code can never be confirmed.
 */
class SignupVerificationService
{
    public const METHOD_SMS = 'sms';
    public const METHOD_EMAIL = 'email';

    public const SETTING_EMAIL = 'site::verifyEmail';
    public const SETTING_PHONE = 'site::verifyPhone';

    public const TOKEN_TTL = 1800;
    public const CODE_TTL = 300;
    public const RESEND_INTERVAL = 60;
    public const SEND_WINDOW = 3600;
    public const MAX_SENDS_PER_WINDOW = 5;
    /** Codes one phone or address may receive per SEND_WINDOW across all waiting accounts (SMS cost, mail bombing). */
    public const MAX_SENDS_PER_DESTINATION = 3;
    public const MAX_ATTEMPTS = 5;
    public const LOCKOUT_DURATION = 900;

    /**
     * @return string[] the channels a new API account must confirm, in the order they are asked
     */
    public static function requiredMethods(): array
    {
        $methods = [];
        if (self::settingOn(self::SETTING_EMAIL)) {
            $methods[] = self::METHOD_EMAIL;
        }
        if (self::settingOn(self::SETTING_PHONE)) {
            $methods[] = self::METHOD_SMS;
        }

        return $methods;
    }

    /**
     * @return string[] the required channels $user has not confirmed yet
     */
    public static function remainingMethods(User $user): array
    {
        return array_values(array_filter(self::requiredMethods(), static function (string $method) use ($user) {
            return $method === self::METHOD_EMAIL
                ? (int) $user->email_verify !== User::EMAIL_VERIFY
                : (int) $user->sms_verified !== User::SMS_VERIFY;
        }));
    }

    private static function settingOn(string $name): bool
    {
        // A site that has the code but not yet the migration has no setting row; getValue() throws then.
        try {
            return (string) Yii::$app->setting->getValue($name) === '1';
        } catch (NotFoundHttpException $e) {
            return false;
        }
    }

    /**
     * An account that leaves the passive state by any other way (an administrator activates or deletes it) no longer
     * waits for a code; otherwise a later suspension could be undone by the user with a code.
     */
    public static function onUserUpdated(AfterSaveEvent $event): void
    {
        $user = $event->sender;
        if (
            !$user instanceof User
            || !array_key_exists('status', $event->changedAttributes)
            || (int) $user->status === User::STATUS_PASSIVE
            || Yii::$app->db->getTableSchema(SignupVerification::tableName()) === null
        ) {
            return;
        }
        SignupVerification::deleteAll(['id_user' => $user->id_user]);
    }

    /**
     * Not when an invitation link activates the account (decision 28) or when new accounts wait for an administrator
     * anyway (auth::user_status).
     */
    public static function appliesToSignup(bool $invitationMatched): bool
    {
        return self::requiredMethods() !== []
            && !$invitationMatched
            && VerifyEmailForm::registrationStatus() === User::STATUS_ACTIVE;
    }

    public static function isPending(User $user): bool
    {
        // AccountStatus::of() runs on every refused login; a site that has the code but not yet the migration must not fail.
        return (int) $user->status === User::STATUS_PASSIVE
            && Yii::$app->db->getTableSchema(SignupVerification::tableName()) !== null
            && SignupVerification::find()->where(['id_user' => $user->id_user])->exists()
            && self::remainingMethods($user) !== [];
    }

    /**
     * A new token makes the previous one unusable.
     *
     * @return array ['token' => string, 'required' => string[], 'remaining' => string[], 'expires_in' => int]
     */
    public static function start(User $user): array
    {
        $token = Yii::$app->security->generateRandomString(48);
        $now = time();

        // Passive first: if anything below fails, the new account waits for an administrator instead of staying active.
        if ((int) $user->status !== User::STATUS_PASSIVE) {
            // save() (not updateAll) so that User::beforeSave() rotates the access token issued at sign-up.
            $user->status = User::STATUS_PASSIVE;
            if (!$user->save(false, ['status', 'verification_token', 'access_token'])) {
                throw new \RuntimeException('The account could not be put on hold for verification.');
            }
        }
        $row = SignupVerification::findOne(['id_user' => $user->id_user]) ?: new SignupVerification([
            'id_user' => $user->id_user,
            'date_create' => date('Y-m-d H:i:s', $now),
        ]);
        $row->token_hash = self::hashToken($token);
        $row->token_expires_at = $now + self::TOKEN_TTL;
        if (!$row->save(false)) {
            throw new \RuntimeException('The sign-up verification could not be saved.');
        }

        return self::verificationFields($token, $user);
    }

    private static function verificationFields(string $token, User $user): array
    {
        return [
            'token' => $token,
            'required' => self::requiredMethods(),
            'remaining' => self::remainingMethods($user),
            'expires_in' => self::TOKEN_TTL,
        ];
    }

    /**
     * @param mixed $token
     * @param mixed $method sms | email
     * @param mixed $telNo E.164, required for sms
     */
    public function send($token, $method, $telNo = null): array
    {
        if (!in_array($method, [self::METHOD_SMS, self::METHOD_EMAIL], true)) {
            return self::failure('Choose SMS or email.', 'invalid_method', 422);
        }
        if ($method === self::METHOD_SMS && !SmsVerificationService::isAvailable()) {
            return self::failure('SMS verification is not available.', 'sms_disabled', 503);
        }
        if ($method === self::METHOD_SMS && (!is_string($telNo) || !preg_match('/^\+[1-9]\d{1,14}\z/', $telNo))) {
            return self::failure('Enter a phone number in international format, e.g. +905551234567.', 'invalid_phone_number', 422);
        }

        $now = time();
        $transaction = Yii::$app->db->beginTransaction();
        $level = $transaction->level;
        try {
            $row = $this->lockByToken($token, $now);
            if ($row === null) {
                return self::failure('The verification link has expired. Sign in again to get a new one.', 'invalid_token', 401);
            }
            $user = $this->lockUser((int) $row->id_user);
            if ($user === null || (int) $user->status !== User::STATUS_PASSIVE) {
                return self::failure('The verification link has expired. Sign in again to get a new one.', 'invalid_token', 401);
            }
            if (!in_array($method, self::remainingMethods($user), true)) {
                return self::failure('This verification is not needed.', 'method_not_required', 422);
            }

            if ((int) $row->locked_until > $now) {
                return self::failure('Too many wrong codes. Try again later.', 'too_many_attempts', 429, (int) $row->locked_until - $now);
            }
            if ((int) $row->last_sent_at > $now - self::RESEND_INTERVAL) {
                return self::failure(
                    'Please wait before requesting another code.',
                    'resend_too_soon',
                    429,
                    max(1, self::RESEND_INTERVAL - ($now - (int) $row->last_sent_at))
                );
            }
            $windowOpen = (int) $row->window_started_at > 0 && $now < (int) $row->window_started_at + self::SEND_WINDOW;
            if ($windowOpen && (int) $row->sent_count >= self::MAX_SENDS_PER_WINDOW) {
                return self::failure(
                    'Code request limit reached. Try again later.',
                    'send_rate_limited',
                    429,
                    (int) $row->window_started_at + self::SEND_WINDOW - $now
                );
            }

            $destination = $method === self::METHOD_SMS ? $telNo : (string) $user->email;
            $recentToDestination = (int) SignupVerification::find()
                ->where(['destination' => $destination])
                ->andWhere(['<>', 'id_user', $user->id_user])
                ->andWhere(['>', 'last_sent_at', $now - self::SEND_WINDOW])
                ->count();
            if ($recentToDestination >= self::MAX_SENDS_PER_DESTINATION) {
                return self::failure('Code request limit reached. Try again later.', 'destination_rate_limited', 429, self::SEND_WINDOW);
            }
            $taken = $method === self::METHOD_SMS && User::find()
                ->where(['tel_no' => $destination])
                ->andWhere(['<>', 'id_user', $user->id_user])
                ->exists();

            $code = sprintf('%06d', random_int(0, 999999));
            $codeHash = Yii::$app->security->generatePasswordHash($code);
            if (!$windowOpen) {
                $row->window_started_at = $now;
                $row->sent_count = 0;
            }
            $row->sent_count = (int) $row->sent_count + 1;
            $row->method = $method;
            $row->destination = $destination;
            $row->code_hash = $codeHash;
            $row->code_expires_at = $now + self::CODE_TTL;
            $row->last_sent_at = $now;
            if ((int) $row->locked_until > 0) {
                $row->attempts = 0;
                $row->locked_until = null;
            }
            if (!$row->save(false)) {
                throw new \RuntimeException('The sign-up code could not be saved.');
            }
            $transaction->commit();
        } finally {
            $this->rollBackIfOpen($transaction, $level);
        }

        $sent = $taken ? 'accepted' : $this->deliver($method, $destination, $code, $user);
        if ($sent === 'failed') {
            SignupVerification::updateAll(
                ['code_hash' => null, 'code_expires_at' => null],
                ['id_user' => $user->id_user, 'code_hash' => $codeHash]
            );

            return self::failure(
                $method === self::METHOD_SMS ? 'The SMS could not be sent. Try again later.' : 'The email could not be sent. Try again later.',
                $method === self::METHOD_SMS ? 'sms_not_sent' : 'email_not_sent',
                503,
                self::RESEND_INTERVAL
            );
        }

        return [
            'success' => true,
            'method' => $method,
            'destination' => self::mask($method, $destination),
            'expires_in' => self::CODE_TTL,
            'resend_in' => self::RESEND_INTERVAL,
            'message' => $method === self::METHOD_SMS
                ? Module::t('If the number can be used, a code is on its way by SMS.')
                : Module::t('A code is on its way to your email address.'),
        ];
    }

    /**
     * @param mixed $token
     * @param mixed $code
     * @return array on success also 'remaining' (string[]) and 'active' (bool)
     */
    public function verify($token, $code): array
    {
        $now = time();
        $transaction = Yii::$app->db->beginTransaction();
        $level = $transaction->level;
        try {
            $row = $this->lockByToken($token, $now);
            $user = $row === null ? null : $this->lockUser((int) $row->id_user);
            if ($row === null || $user === null || (int) $user->status !== User::STATUS_PASSIVE) {
                return self::failure('The verification link has expired. Sign in again to get a new one.', 'invalid_token', 401);
            }
            if ((int) $row->locked_until > $now) {
                return self::failure('Too many wrong codes. Try again later.', 'too_many_attempts', 429, (int) $row->locked_until - $now);
            }
            if ($row->code_hash === null || (int) $row->code_expires_at < $now) {
                return self::failure('The code has expired. Request a new one.', 'code_expired', 422);
            }

            $valid = is_string($code) && preg_match('/^\d{6}\z/', $code)
                && Yii::$app->security->validatePassword($code, $row->code_hash);
            if (!$valid) {
                $row->attempts = (int) $row->attempts + 1;
                $locked = (int) $row->attempts >= self::MAX_ATTEMPTS;
                if ($locked) {
                    $row->code_hash = null;
                    $row->code_expires_at = null;
                    $row->locked_until = $now + self::LOCKOUT_DURATION;
                }
                $row->save(false);
                $transaction->commit();

                return $locked
                    ? self::failure('Too many wrong codes. Try again later.', 'too_many_attempts', 429, self::LOCKOUT_DURATION)
                    : self::failure('The code is not correct.', 'invalid_code', 422) + ['attempts_left' => self::MAX_ATTEMPTS - (int) $row->attempts];
            }

            if ($row->method === self::METHOD_SMS) {
                $inner = Yii::$app->db->beginTransaction();
                try {
                    $saved = $user->verifySmsPhone((string) $row->destination);
                    $inner->commit();
                } catch (IntegrityException $e) {
                    $inner->rollBack();
                    $saved = false;
                }
                if (!$saved) {
                    $row->code_hash = null;
                    $row->code_expires_at = null;
                    $row->save(false);
                    $transaction->commit();

                    return self::failure('This phone number cannot be used. Try another number.', 'phone_unavailable', 422);
                }
            } else {
                $user->email_verify = User::EMAIL_VERIFY;
                if (!$user->save(false, ['email_verify'])) {
                    throw new \RuntimeException('The email could not be marked as verified.');
                }
            }

            $remaining = self::remainingMethods($user);
            if ($remaining !== []) {
                // The next channel may be asked for at once; the wait between sends is per channel request.
                $row->code_hash = null;
                $row->code_expires_at = null;
                $row->attempts = 0;
                $row->last_sent_at = null;
                $row->save(false);
                $transaction->commit();

                return ['success' => true, 'active' => false, 'remaining' => $remaining, 'user' => $user];
            }

            // If the site started requiring administrator approval meanwhile, the codes prove the channels but do not
            // stand in for the approval.
            $active = VerifyEmailForm::registrationStatus() === User::STATUS_ACTIVE;
            $user->status = $active ? User::STATUS_ACTIVE : User::STATUS_PASSIVE;
            if (!$user->save(false, ['status'])) {
                throw new \RuntimeException('The account could not be activated.');
            }
            $row->delete();
            $transaction->commit();
        } finally {
            $this->rollBackIfOpen($transaction, $level);
        }

        return ['success' => true, 'active' => $active, 'remaining' => [], 'user' => $user];
    }

    /**
     * @return string accepted | unknown | failed
     */
    private function deliver(string $method, string $destination, string $code, User $user): string
    {
        $minutes = (int) (self::CODE_TTL / 60);
        try {
            if ($method === self::METHOD_SMS) {
                $result = Yii::$app->notification->sendSms(
                    $destination,
                    Module::t('Verification code {code}; valid for {minutes} minutes.', ['code' => $code, 'minutes' => $minutes])
                );
                if (!empty($result['success'])) {
                    return 'accepted';
                }

                return ($result['status'] ?? '') === 'unknown' ? 'unknown' : 'failed';
            }

            $sent = Yii::$app->site->mailer->compose()
                ->setFrom([Yii::$app->setting->getValue('email::address') => Yii::$app->setting->getValue('email::displayname')])
                ->setTo($destination)
                ->setSubject(Module::t('Your verification code'))
                ->setTextBody(Module::t(
                    'Hello {name}, your verification code is {code}. It is valid for {minutes} minutes.',
                    ['name' => (string) $user->username, 'code' => $code, 'minutes' => $minutes]
                ))
                ->send();

            return $sent ? 'accepted' : 'failed';
        } catch (\Throwable $e) {
            Yii::error('Sign-up verification code not delivered (' . $method . '): ' . $e->getMessage(), __METHOD__);

            // A thrown SMS call may still have reached the provider; an email that threw did not go out.
            return $method === self::METHOD_SMS ? 'unknown' : 'failed';
        }
    }

    /**
     * @param mixed $token
     */
    // Locks the verification row before the user row (the token is the only key we get), the reverse of
    // SmsVerificationService. The two never run in one flow: that service needs an active account, this one a passive one.
    private function lockByToken($token, int $now): ?SignupVerification
    {
        if (!is_string($token) || $token === '') {
            return null;
        }
        $row = $this->fetchWithLock(SignupVerification::find()->where(['token_hash' => self::hashToken($token)]));

        return $row !== null && (int) $row->token_expires_at >= $now ? $row : null;
    }

    private function lockUser(int $idUser): ?User
    {
        return $this->fetchWithLock(User::find()->where(['id_user' => $idUser]));
    }

    /**
     * SELECT ... FOR UPDATE where the driver supports it (same approach as SmsVerificationService::fetchWithLock()).
     *
     * @param \yii\db\ActiveQuery $query
     * @return \yii\db\ActiveRecord|null
     */
    private function fetchWithLock($query)
    {
        if (!in_array(Yii::$app->db->getDriverName(), ['mysql', 'pgsql'], true)) {
            return $query->one();
        }
        $sql = rtrim($query->createCommand()->getRawSql(), " \t\n\r\0\x0B;") . ' FOR UPDATE';
        $modelClass = $query->modelClass;

        return $modelClass::findBySql($sql)->one();
    }

    private function rollBackIfOpen(Transaction $transaction, int $level): void
    {
        if ($transaction->isActive && $transaction->level === $level) {
            $transaction->rollBack();
        }
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * "+90 5** *** 12 34" style for phones (last four digits shown), "a***@example.com" for email.
     */
    public static function mask(string $method, string $destination): string
    {
        if ($method === self::METHOD_SMS) {
            $digits = substr($destination, 1);
            return '+' . str_repeat('*', max(0, strlen($digits) - 4)) . substr($digits, -4);
        }
        $at = strpos($destination, '@');
        if ($at === false || $at === 0) {
            return '***';
        }

        return substr($destination, 0, 1) . '***' . substr($destination, $at);
    }

    private static function failure(string $message, string $error, int $httpStatus, ?int $retryAfter = null): array
    {
        return [
            'success' => false,
            'error' => $error,
            'message' => Module::t($message),
            'http_status' => $httpStatus,
            'retry_after' => $retryAfter,
        ];
    }
}
