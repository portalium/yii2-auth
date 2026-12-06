<?php

namespace portalium\auth\components;

use portalium\user\models\User;
use Yii;

// Known limit: linking needs no password, so whoever holds an open session can link their own Google and confirm with it.
class IdentityConfirmation
{
    public const FRESH_SECONDS = 600;

    public const SESSION_KEY = 'auth.identityConfirmed';

    public static function byProviderToken(User $user, string $provider, string $idToken): bool
    {
        if ($idToken === '' || !self::accepts((int) $user->id_user, $provider)) {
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

        return self::accepts((int) $user->id_user, $provider)
            && $identity !== null && $identity[0] === $provider && $linked !== null && hash_equals((string) $linked, $identity[1])
            && $issuedAt >= time() - self::FRESH_SECONDS;
    }

    public static function provider(int $idUser): ?string
    {
        return self::providers($idUser)[0] ?? null;
    }

    /**
     * @return string[]
     */
    public static function providers(int $idUser): array
    {
        return array_values(array_filter([OAuthLink::GOOGLE, OAuthLink::APPLE], function ($provider) use ($idUser) {
            return self::accepts($idUser, $provider);
        }));
    }

    public static function accepts(int $idUser, string $provider): bool
    {
        return in_array($provider, [OAuthLink::GOOGLE, OAuthLink::APPLE], true)
            && isset(OAuthLink::identities($idUser)[$provider])
            && OAuthLink::enabled($provider);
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
