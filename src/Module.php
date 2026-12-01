<?php

namespace portalium\auth;

use portalium\base\Event;
use portalium\auth\components\AuthLogListener;
use portalium\auth\components\RegistrationRequirements;
use portalium\auth\components\TriggerActions;
use portalium\user\Module as UserModule;

class Module extends \portalium\base\Module
{
    public static $tablePrefix = 'auth_';
    
    public static $name = 'Auth';

    
    public static $icon = 'key';
    public static $description = 'Auth Module';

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
    }
}
