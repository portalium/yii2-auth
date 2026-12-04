<?php

namespace portalium\auth;

use portalium\base\Event;
use portalium\auth\components\AuthLogListener;
use portalium\auth\components\OAuthLegacyLink;
use portalium\auth\components\RegistrationRequirements;
use portalium\auth\components\SignupVerificationService;
use portalium\auth\components\TriggerActions;
use portalium\user\models\User;
use portalium\user\Module as UserModule;
use yii\db\BaseActiveRecord;

class Module extends \portalium\base\Module
{
    public static $tablePrefix = 'auth_';
    
    public static $name = 'Auth';

    
    public static $icon = 'key';
    public static $description = 'Auth Module';

    /**
     * One-time Google/Apple link of old accounts (OAuthLegacyLink): provider => domains whose mailboxes that provider
     * runs. Only addresses on these domains are linked; an empty list turns the link off for that provider.
     *
     * @var array<string, string[]>
     */
    public $legacyLinkDomains = OAuthLegacyLink::DEFAULT_DOMAINS;

    /** @var int days after an account was listed (by the migration) that it may still be linked; 0 or less turns it off */
    public $legacyLinkDays = OAuthLegacyLink::DEFAULT_DAYS;

    /** @var string|null last moment of the one-time link (any strtotime() text); when set, it replaces legacyLinkDays */
    public $legacyLinkUntil;

    // Auth events
    const EVENT_ON_LOGIN = 'onLogin';
    const EVENT_ON_LOGOUT = 'onLogout';
    const EVENT_ON_SIGNUP = 'onSignup';

    /** "Complete registration" step (RegistrationRequirements, RegistrationEvent) */
    const EVENT_REGISTRATION_REQUIREMENTS = 'registrationRequirements';
    const EVENT_REGISTRATION_ACCEPT = 'registrationAccept';

    /**
     * OAuth server for MCP clients (OauthController); the discovery documents live where the standards put them.
     * Written as pattern/route arrays: portalium\web\Bootstrap appends the rules of all modules to one list, which
     * drops "pattern => route" keys.
     */
    public $urlRules = [
        ['pattern' => '.well-known/oauth-protected-resource/<path:.+>', 'route' => 'auth/oauth/protected-resource'],
        ['pattern' => '.well-known/oauth-protected-resource', 'route' => 'auth/oauth/protected-resource'],
        ['pattern' => '.well-known/oauth-authorization-server', 'route' => 'auth/oauth/metadata'],
        ['pattern' => 'oauth/register', 'route' => 'auth/oauth/register'],
        ['pattern' => 'oauth/authorize', 'route' => 'auth/oauth/authorize'],
        ['pattern' => 'oauth/token', 'route' => 'auth/oauth/token'],
    ];

    public $apiRules = [
        [
            'class' => 'yii\rest\UrlRule',
            'controller' => [
                'auth/default',
            ],
            'extraPatterns' => [
                'POST request-sms-verification' => 'request-sms-verification',
                'POST verify-sms-verification' => 'verify-sms-verification',
                'POST request-email-change' => 'request-email-change',
                'POST verify-email-change' => 'verify-email-change',
                'POST signup-verification-send' => 'signup-verification-send',
                'POST signup-verification-verify' => 'signup-verification-verify',
            ],
        ],
    ];
    
    public static function moduleInit()
    {
        self::registerTranslation('auth','@portalium/auth/messages',[
            'auth' => 'auth.php',
        ]);
    }

    public static function t($message, array $params = [])
    {
        return parent::coreT('auth', $message, $params);
    }

    public function registerEvents()
    {
        AuthLogListener::register();
        RegistrationRequirements::register();
        Event::on($this::className(), UserModule::EVENT_USER_DELETE_BEFORE, [new TriggerActions(), 'onUserDeleteBefore']);
        Event::on($this::className(), UserModule::EVENT_USER_ANONYMIZE_BEFORE, [new TriggerActions(), 'onUserAnonymizeBefore']);
        Event::on(User::class, BaseActiveRecord::EVENT_AFTER_UPDATE, [SignupVerificationService::class, 'onUserUpdated']);
    }
}
