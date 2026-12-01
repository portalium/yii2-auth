<?php

namespace portalium\auth\components;

use Yii;
use yii\httpclient\Client;

/**
 * Revokes the app's Sign in with Apple tokens for a user, as Apple requires when an account is deleted.
 *
 * The app sends a fresh authorization code from Sign in with Apple; it is exchanged for a refresh token, which is
 * then revoked. Afterwards the app no longer appears under the user's "Sign in with Apple" apps, and a later sign-up
 * is treated as a new one (Apple sends the name again). Apple answers right away; there is no approval to wait for.
 */
class AppleTokenRevoker
{
    private const TOKEN_URL = 'https://appleid.apple.com/auth/token';
    private const REVOKE_URL = 'https://appleid.apple.com/auth/revoke';
    private const TIMEOUT = 10;

    /**
     * @param Client|null $client the HTTP client to use; tests pass one that does not reach Apple
     * @return bool true when Apple confirmed the revocation; failures are logged, never thrown
     */
    public static function revoke(string $authorizationCode, ?Client $client = null): bool
    {
        try {
            $clientId = (string) Yii::$app->setting->getValue('auth::appleClientId');
            $helper = Yii::createObject([
                'class' => AppleJWTHelper::class,
                'teamId' => Yii::$app->setting->getValue('auth::appleTeamId'),
                'keyId' => Yii::$app->setting->getValue('auth::appleKeyId'),
                'clientId' => $clientId,
            ]);
            $clientSecret = $helper->createClientSecret();

            $client = $client ?? new Client();
            $tokens = $client->createRequest()
                ->setMethod('POST')
                ->setUrl(self::TOKEN_URL)
                ->setOptions(['timeout' => self::TIMEOUT])
                ->setData([
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'code' => $authorizationCode,
                    'grant_type' => 'authorization_code',
                ])
                ->send();
            if (!$tokens->isOk) {
                Yii::warning('Apple token exchange failed: HTTP ' . $tokens->statusCode . ' ' . ($tokens->data['error'] ?? ''), __METHOD__);
                return false;
            }

            $token = $tokens->data['refresh_token'] ?? null;
            $hint = 'refresh_token';
            if (empty($token)) {
                $token = $tokens->data['access_token'] ?? null;
                $hint = 'access_token';
            }
            if (empty($token)) {
                Yii::warning('Apple token exchange returned no token', __METHOD__);
                return false;
            }

            $revoke = $client->createRequest()
                ->setMethod('POST')
                ->setUrl(self::REVOKE_URL)
                ->setOptions(['timeout' => self::TIMEOUT])
                ->setData([
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'token' => $token,
                    'token_type_hint' => $hint,
                ])
                ->send();
            if (!$revoke->isOk) {
                Yii::warning('Apple token revoke failed: HTTP ' . $revoke->statusCode . ' ' . ($revoke->data['error'] ?? ''), __METHOD__);
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            Yii::warning('Apple token revoke failed: ' . get_class($e) . ' ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }
}
