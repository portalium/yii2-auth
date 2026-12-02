<?php

namespace portalium\auth\components;

use portalium\auth\models\AuthLog;
use portalium\auth\Module;
use portalium\user\models\User;
use Throwable;
use Yii;
use yii\db\Query;

/**
 * One-time Google/Apple link for accounts from before identities were stored (auth_oauth_legacy_link).
 *
 * The old sign-in matched accounts by email and stored no provider user id, and nothing records which accounts it
 * created, so since 2026-11-04 those accounts were refused for good. The migration lists every active, real account
 * that had no identity and no sign-up source row. A listed account is linked on its first Google/Apple sign-in, once,
 * only when all hold (decision 2026-12-02): the account is active and not virtual, the provider verified the email,
 * the address is on a domain that provider runs (it owns the mailbox, so its token proves what a password reset email
 * would), the provider is not linked to the account yet, the account does not sign in with its company only, and the
 * cut-off has not passed. Anyone else signs in with the password (or resets it) and links from the profile.
 */
class OAuthLegacyLink
{
    /** Domains whose mailboxes the provider runs, per provider; the module's legacyLinkDomains replaces this. */
    public const DEFAULT_DOMAINS = [
        OAuthLink::GOOGLE => ['gmail.com', 'googlemail.com'],
        OAuthLink::APPLE => ['privaterelay.appleid.com', 'icloud.com', 'me.com', 'mac.com'],
    ];

    /** Days a listed account may still be linked this way, counted from the moment it was listed. */
    public const DEFAULT_DAYS = 90;

    /**
     * Links the identity to the existing account if it qualifies, uses up its listing and logs it.
     *
     * @return bool whether the account was linked (the caller then signs in to it)
     */
    public static function link(User $user, string $provider, string $providerId, string $email, array $userData): bool
    {
        $idUser = (int) $user->id_user;
        if ((int) $user->status !== User::STATUS_ACTIVE || (int) $user->is_virtual === User::IS_VIRTUAL_TRUE) {
            return false;
        }
        if (!OAuthAccount::providerVerified($userData) || !self::domainAllowed($provider, $email)) {
            return false;
        }
        if (Yii::$app->db->getTableSchema(self::table(), true) === null) {
            return false;
        }
        $listedAt = (new Query())->select('date_create')->from(self::table())->where(['id_user' => $idUser])->scalar();
        if ($listedAt === false || !self::open((string) $listedAt)) {
            return false;
        }
        if (isset(OAuthLink::identities($idUser)[$provider]) || ProviderAccount::corporateOnly($user)) {
            return false;
        }

        $transaction = Yii::$app->db->beginTransaction();
        try {
            if (OAuthLink::link($idUser, $provider, $providerId, $email) !== null) {
                $transaction->rollBack();
                return false;
            }
            Yii::$app->db->createCommand()->delete(self::table(), ['id_user' => $idUser])->execute();
            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();
            throw $e;
        }
        AuthLogger::record(AuthLog::EVENT_PROVIDER_LINK, [
            'method' => $provider,
            'reason' => 'legacy_account',
            'id_user' => $idUser,
            'username' => $email,
        ]);

        return true;
    }

    /** Whether the address is on one of the provider's domains (exact match, case does not matter). */
    public static function domainAllowed(string $provider, string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }
        $domain = strtolower(trim(substr($email, $at + 1)));
        $domains = array_map(static fn ($d) => strtolower(trim((string) $d)), self::domains()[$provider] ?? []);

        return $domain !== '' && in_array($domain, $domains, true);
    }

    /**
     * Whether an account listed at $listedAt may still be linked: before legacyLinkUntil when that is set, else
     * within legacyLinkDays of the listing (0 or less turns it off).
     */
    public static function open(string $listedAt): bool
    {
        $module = self::module();
        $until = $module !== null ? $module->legacyLinkUntil : null;
        if ($until !== null && $until !== '') {
            $end = strtotime((string) $until);
        } else {
            $days = $module !== null ? (int) $module->legacyLinkDays : self::DEFAULT_DAYS;
            $start = strtotime($listedAt);
            $end = $days > 0 && $start !== false ? $start + $days * 86400 : false;
        }

        return $end !== false && time() < $end;
    }

    /** @return array<string, string[]> */
    public static function domains(): array
    {
        $module = self::module();

        return $module !== null ? (array) $module->legacyLinkDomains : self::DEFAULT_DOMAINS;
    }

    public static function table(): string
    {
        return Module::$tablePrefix . 'oauth_legacy_link';
    }

    private static function module(): ?Module
    {
        $module = Yii::$app->getModule('auth');

        return $module instanceof Module ? $module : null;
    }
}
