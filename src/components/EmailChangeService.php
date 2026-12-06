<?php

namespace portalium\auth\components;

use portalium\auth\Module;
use portalium\auth\models\EmailChange;
use portalium\user\models\User;
use Yii;
use yii\db\IntegrityException;
use yii\db\Transaction;
use yii\validators\EmailValidator;

/**
 * The signed-in user changes their email: password + new address get a 6-digit code at the new address, the code
 * makes the change. The old address is told afterwards. Wrong passwords and wrong codes share one attempt counter.
 */
class EmailChangeService
{
    public const CODE_TTL = 300;
    public const RESEND_INTERVAL = 60;
    public const SEND_WINDOW = 3600;
    public const MAX_SENDS_PER_WINDOW = 5;
    public const MAX_ATTEMPTS = 5;
    public const LOCKOUT_DURATION = 900;

    /**
     * @param mixed $email
     * @param mixed $password     */
    public function requestCode($email, $password, bool $identityConfirmed = false): array
    {
        $email = is_string($email) ? trim($email) : '';
        if ($email === '' || !(new EmailValidator())->validate($email) || mb_strlen($email) > 255) {
            return self::failure('Enter a valid email address.', 'invalid_email', 422);
        }
        if (!$identityConfirmed && (!is_string($password) || $password === '')) {
            return self::failure('Enter your password.', 'password_required', 400);
        }

        $now = time();
        $transaction = Yii::$app->db->beginTransaction();
        $level = $transaction->level;
        try {
            $user = $this->lockUser();
            if ($user === null) {
                return self::failure('User not found.', 'user_not_found', 404);
            }
            $row = $this->lockRow() ?: new EmailChange(['id_user' => $user->id_user, 'sent_count' => 0, 'attempts' => 0]);

            if ((int) $row->locked_until > $now) {
                return self::failure('Too many wrong attempts. Try again later.', 'too_many_attempts', 429, (int) $row->locked_until - $now);
            }
            if ((int) $row->locked_until > 0) {
                $row->attempts = 0;
                $row->locked_until = null;
            }
            if (!$identityConfirmed && !$user->validatePassword($password)) {
                $result = $this->countFailure($row, $now, 'The password is incorrect.', 'invalid_password', 403);
                $transaction->commit();
                return $result;
            }
            if (strcasecmp($email, (string) $user->email) === 0) {
                return self::failure('This is already your email address.', 'same_email', 422);
            }
            if (self::emailTaken($email, $user)) {
                return self::failure('This email address cannot be used.', 'email_unavailable', 422);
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

            $code = sprintf('%06d', random_int(0, 999999));
            $codeHash = Yii::$app->security->generatePasswordHash($code);
            if (!$windowOpen) {
                $row->window_started_at = $now;
                $row->sent_count = 0;
            }
            $row->sent_count = (int) $row->sent_count + 1;
            $row->new_email = $email;
            $row->code_hash = $codeHash;
            $row->code_expires_at = $now + self::CODE_TTL;
            $row->last_sent_at = $now;
            self::save($row);
            $transaction->commit();
        } finally {
            self::rollBackIfOpen($transaction, $level);
        }

        if (!$this->mailCode($email, $code, $user)) {
            EmailChange::updateAll(['code_hash' => null, 'code_expires_at' => null], ['id_user' => $user->id_user, 'code_hash' => $codeHash]);

            return self::failure('The email could not be sent. Try again later.', 'email_not_sent', 503, self::RESEND_INTERVAL);
        }

        return [
            'success' => true,
            'status' => 'pending',
            'expires_in' => self::CODE_TTL,
            'retry_after' => self::RESEND_INTERVAL,
            'message' => Module::t('We sent a 6-digit code to {email}.', ['email' => $email]),
        ];
    }

    /**
     * @param mixed $code
     */
    public function verifyCode($code): array
    {
        $now = time();
        $transaction = Yii::$app->db->beginTransaction();
        $level = $transaction->level;
        try {
            $user = $this->lockUser();
            if ($user === null) {
                return self::failure('User not found.', 'user_not_found', 404);
            }
            $row = $this->lockRow();
            if ($row !== null && (int) $row->locked_until > $now) {
                return self::failure('Too many wrong attempts. Try again later.', 'too_many_attempts', 429, (int) $row->locked_until - $now);
            }
            if ($row === null || !$row->code_hash) {
                return self::failure('Request a new code.', 'code_not_found', 422);
            }
            if ((int) $row->code_expires_at < $now) {
                $row->code_hash = null;
                $row->code_expires_at = null;
                self::save($row);
                $transaction->commit();
                return self::failure('The code has expired. Request a new one.', 'code_expired', 422);
            }
            if (!is_string($code) || !preg_match('/^\d{6}\z/', $code) || !Yii::$app->security->validatePassword($code, $row->code_hash)) {
                $result = $this->countFailure($row, $now, 'The code is wrong.', 'invalid_code', 422);
                $transaction->commit();
                return $result;
            }

            $newEmail = (string) $row->new_email;
            $oldEmail = (string) $user->email;
            if (self::emailTaken($newEmail, $user)) {
                self::clearCode($row);
                self::save($row);
                $transaction->commit();
                return self::failure('This email address cannot be used.', 'email_unavailable', 422);
            }

            $user->email = $newEmail;
            $user->email_verify = User::EMAIL_VERIFY;
            // A reset link mailed to the old address must not outlive the change.
            $user->password_reset_token = null;
            $inner = Yii::$app->db->beginTransaction();
            try {
                $saved = $user->save(false, ['email', 'email_verify', 'password_reset_token']);
                $inner->commit();
            } catch (IntegrityException $e) {
                $inner->rollBack();
                self::clearCode($row);
                self::save($row);
                $transaction->commit();
                return self::failure('This email address cannot be used.', 'email_unavailable', 422);
            }
            if (!$saved) {
                throw new \RuntimeException('The new email could not be saved.');
            }
            self::clearCode($row);
            $row->attempts = 0;
            self::save($row);
            $transaction->commit();
        } finally {
            self::rollBackIfOpen($transaction, $level);
        }

        ContactChangeNotice::send($oldEmail, $user, Module::t('The email address of your account was changed to {value}.', [
            'value' => SignupVerificationService::mask(SignupVerificationService::METHOD_EMAIL, $newEmail),
        ]));

        return [
            'success' => true,
            'status' => 'verified',
            'email' => $newEmail,
            'message' => Module::t('Your email address was changed.'),
        ];
    }

    private function countFailure(EmailChange $row, int $now, string $message, string $error, int $httpStatus): array
    {
        $row->attempts = (int) $row->attempts + 1;
        $locked = (int) $row->attempts >= self::MAX_ATTEMPTS;
        if ($locked) {
            self::clearCode($row);
            $row->locked_until = $now + self::LOCKOUT_DURATION;
        }
        self::save($row);

        return $locked
            ? self::failure('Too many wrong attempts. Try again later.', 'too_many_attempts', 429, self::LOCKOUT_DURATION)
            : self::failure($message, $error, $httpStatus);
    }

    private function mailCode(string $email, string $code, User $user): bool
    {
        try {
            return (bool) Yii::$app->site->mailer->compose()
                ->setFrom([Yii::$app->setting->getValue('email::address') => Yii::$app->setting->getValue('email::displayname')])
                ->setTo($email)
                ->setSubject(Module::t('Your verification code'))
                ->setTextBody(Module::t(
                    'Hello {name}, your verification code is {code}. It is valid for {minutes} minutes.',
                    ['name' => (string) $user->username, 'code' => $code, 'minutes' => (int) (self::CODE_TTL / 60)]
                ))
                ->send();
        } catch (\Throwable $e) {
            Yii::error('Email change code not delivered: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    private static function emailTaken(string $email, User $user): bool
    {
        return User::find()->where(['email' => $email])->andWhere(['<>', 'id_user', $user->id_user])->exists();
    }

    private static function clearCode(EmailChange $row): void
    {
        $row->new_email = null;
        $row->code_hash = null;
        $row->code_expires_at = null;
    }

    private static function save(EmailChange $row): void
    {
        if (!$row->save(false)) {
            throw new \RuntimeException('The email change could not be saved.');
        }
    }

    private function lockUser(): ?User
    {
        return self::fetchWithLock(User::find()->where(['id_user' => Yii::$app->user->id]));
    }

    private function lockRow(): ?EmailChange
    {
        return self::fetchWithLock(EmailChange::find()->where(['id_user' => Yii::$app->user->id]));
    }

    /**
     * @param \yii\db\ActiveQuery $query
     * @return \yii\db\ActiveRecord|null
     */
    private static function fetchWithLock($query)
    {
        if (!in_array(Yii::$app->db->getDriverName(), ['mysql', 'pgsql'], true)) {
            return $query->one();
        }
        $sql = rtrim($query->createCommand()->getRawSql(), " \t\n\r\0\x0B;") . ' FOR UPDATE';
        $modelClass = $query->modelClass;

        return $modelClass::findBySql($sql)->one();
    }

    private static function rollBackIfOpen(Transaction $transaction, int $level): void
    {
        if ($transaction->isActive && $transaction->level === $level) {
            $transaction->rollBack();
        }
    }

    private static function failure(string $message, string $error, int $httpStatus, ?int $retryAfter = null): array
    {
        $result = [
            'success' => false,
            'error' => $error,
            'message' => Module::t($message),
            'http_status' => $httpStatus,
        ];
        if ($retryAfter !== null) {
            $result['retry_after'] = $retryAfter;
        }

        return $result;
    }
}
