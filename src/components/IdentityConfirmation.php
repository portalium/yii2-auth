<?php

namespace portalium\auth\components;

use portalium\user\models\User;
use Yii;
use yii\db\Query;

/**
 * Google/Apple accounts have no password they know, so before a phone/email change or account deletion they sign in
 * with the linked identity again; the token must be fresh, or one kept since sign-in proves no more than the session.
 */
class IdentityConfirmation
{
    public const FRESH_SECONDS = 600;

    public const SESSION_KEY = 'auth.identityConfirmed';

    public const SIGNUP_LINK_SECONDS = 60;

    public static function byProviderToken(User $user, string $provider, string $idToken): bool
    {
        if ($idToken === '' || self::provider((int) $user->id_user) !== $provider) {
            return false;
        }
        try {
            $userData = $provider === OAuthLink::GOOGLE ? self::googleUserData($idToken) : self::appleUserData($idToken, null, false);
        } catch (\Throwable $e) {
            Yii::error('Identity confirmation token check failed: ' . $e->getMessage(), 'oauth');
            $userData = false;
        }

        return is_array($userData) && self::matches($user, $provider, $userData);
    }

    public static function matches(User $user, string $provider, array $userData): bool
    {
        $identity = OAuthLink::identityOf($userData);
        $linked = OAuthLink::identities((int) $user->id_user)[$provider]['provider_id'] ?? null;
        $issuedAt = (int) ($userData['iat'] ?? 0);

        return self::provider((int) $user->id_user) === $provider
            && $identity !== null && $identity[0] === $provider && $linked !== null && hash_equals((string) $linked, $identity[1])
            && $issuedAt >= time() - self::FRESH_SECONDS;
    }

    /**
     * The provider the account can confirm with: the one it was opened with, if enabled, and only while the identity
     * linked at sign-up is still the one linked. Linking and unlinking need no password, so an identity linked later
     * could be anyone's who held an open session. Accounts from before auth_signup_source (2026-11-05) have none and
     * use the password (or reset it).
     */
    public static function provider(int $idUser): ?string
    {
        $signup = (new Query())->select(['source', 'date_create'])->from(SignupSource::table())->where(['id_user' => $idUser])->one();
        $source = $signup['source'] ?? null;
        $provider = $source === SignupSource::GOOGLE ? OAuthLink::GOOGLE : ($source === SignupSource::APPLE ? OAuthLink::APPLE : null);
        $identity = $provider !== null ? (OAuthLink::identities($idUser)[$provider] ?? null) : null;
        if ($identity === null || !OAuthLink::enabled($provider)) {
            return null;
        }
        // The sign-up row is stamped by PHP, the identity by the database (NOW()); their clocks may differ by a time zone.
        $dbAhead = (int) strtotime((string) Yii::$app->db->createCommand('SELECT NOW()')->queryScalar()) - time();
        $gap = (int) strtotime((string) $identity['date_create']) - $dbAhead - (int) strtotime((string) $signup['date_create']);

        return abs($gap) <= self::SIGNUP_LINK_SECONDS ? $provider : null;
    }

    // On the web the confirmation arrives on the provider callback, while the form waits on another page.
    public static function remember(int $idUser): void
    {
        Yii::$app->session->set(self::SESSION_KEY, ['id_user' => $idUser, 'until' => time() + self::FRESH_SECONDS]);
    }

    public static function remembered(int $idUser): bool
    {
        $confirmed = Yii::$app->session->get(self::SESSION_KEY);

        return is_array($confirmed) && (int) ($confirmed['id_user'] ?? 0) === $idUser && (int) ($confirmed['until'] ?? 0) >= time();
    }

    public static function forget(): void
    {
        Yii::$app->session->remove(self::SESSION_KEY);
    }

    /**
     * @return array|false
     */
    public static function googleUserData(string $idToken)
    {
        $client = Yii::createObject([
            'class' => OAuthClient::class,
            'clientId' => Yii::$app->setting->getValue('auth::googleClientId'),
            'clientIds' => [
                Yii::$app->setting->getValue('auth::googleClientId'),
                'xxxxxxxxxxxx-xxxxxxxxxxxxxxxxxxxxxxx.apps.googleusercontent.com'
            ],
            'provider' => 'google',
        ]);

        return $client->verifyIdToken($idToken);
    }

    /**
     * @param mixed $userParam
     * @return array|false
     */
    public static function appleUserData($idToken, $userParam = null, bool $requireEmail = true)
    {
        $appleHelper = Yii::createObject([
            'class' => AppleJWTHelper::class,
            'teamId' => Yii::$app->setting->getValue('auth::appleTeamId'),
            'keyId' => Yii::$app->setting->getValue('auth::appleKeyId'),
            'clientId' => Yii::$app->setting->getValue('auth::appleClientId'),
        ]);

        $tokenData = $appleHelper->decodeIdToken($idToken);
        if (!$tokenData || empty($tokenData['sub']) || ($requireEmail && empty($tokenData['email']))) {
            return false;
        }

        $userData = [
            'apple_id' => $tokenData['sub'],
            'email' => $tokenData['email'] ?? '',
            'email_verified' => $tokenData['email_verified'] ?? false,
            'nonce' => $tokenData['nonce'] ?? null,
            'iat' => $tokenData['iat'] ?? null,
            'name' => '',
            'given_name' => '',
            'family_name' => '',
            'picture' => '',
        ];

        if ($userParam) {
            $user = is_string($userParam) ? json_decode($userParam, true) : $userParam;
            if (isset($user['name'])) {
                $userData['given_name'] = $user['name']['firstName'] ?? '';
                $userData['family_name'] = $user['name']['lastName'] ?? '';
                $userData['name'] = trim($userData['given_name'] . ' ' . $userData['family_name']);
            }
        }

        return $userData;
    }
}
