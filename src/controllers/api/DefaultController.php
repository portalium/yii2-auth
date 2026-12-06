<?php

namespace portalium\auth\controllers\api;

use Exception;
use Yii;
use yii\filters\ContentNegotiator;
use yii\filters\auth\HttpBearerAuth;
use yii\filters\Cors;
use yii\filters\RateLimiter;
use yii\web\Response;
use portalium\auth\models\LoginForm;
use portalium\auth\models\SignupForm;
use portalium\user\models\User;
use portalium\user\components\UserDeleter;
use portalium\user\components\UserDeleteException;
use portalium\auth\components\AppleTokenRevoker;
use portalium\auth\components\ProviderAccount;
use portalium\auth\components\LoginThrottle;
use portalium\auth\components\AccountStatus;
use portalium\auth\components\AuthLogger;
use portalium\auth\models\AuthLog;
use portalium\auth\components\ApiAccess;
use portalium\auth\components\OAuthAccount;
use portalium\auth\components\OAuthLink;
use portalium\auth\components\RegistrationRequirements;
use portalium\auth\components\EmailChangeService;
use portalium\auth\components\IdentityConfirmation;
use portalium\auth\components\SmsVerificationService;
use portalium\auth\components\SignupVerificationService;
use portalium\auth\Module;
use portalium\auth\models\PasswordResetRequestForm;
use portalium\auth\models\ResetPasswordForm;
use yii\base\InvalidParamException;
use yii\rest\Controller;
use portalium\openapi\attributes as Doc;
use portalium\helpers\RestHelper;

#[Doc\Tag('Authentication', 'Sign in, sign up and password reset. These endpoints need no token; a successful sign-in returns one in `user.access_token`.')]
#[Doc\Operation(
    action: [
        'login', 'signup', 'google-signin', 'apple-signin', 'connect', 'disconnect', 'profile', 'delete-account',
        'request-password-reset', 'reset-password', 'request-sms-verification', 'verify-sms-verification',
        'request-email-change', 'verify-email-change', 'signup-verification-send', 'signup-verification-verify',
    ],
    audience: Doc\Operation::PUBLIC,
    method: 'POST',
)]
class DefaultController extends Controller
{
    /** API document shapes (portalium/yii2-openapi) */
    private const DOC_USER = [
        'id' => 'integer',
        'email' => 'string',
        'username' => 'string',
        'first_name' => 'string?',
        'last_name' => 'string?',
        'access_token' => 'string - Only for an active, signed-in account; send it as `Authorization: Bearer <token>`',
    ];
    private const DOC_STATUS = 'enum:active,pending_approval,email_not_verified,verification_required,inactive,api_login_disabled,'
        . 'api_signup_disabled,provider_email_not_verified - Machine-readable result';
    private const DOC_VERIFICATION = [
        'token' => 'string - Sign-up verification token: only for signup-verification-send / -verify, not a login token',
        'required' => 'array - Channels the site requires (site::verifyEmail, site::verifyPhone): email, sms',
        'remaining' => 'array - Required channels not confirmed yet; ask for a code for each, in this order',
        'expires_in' => 'integer - Seconds the token stays valid; after that, sign in again to get a new one',
    ];
    private const DOC_SIGNUP_CODE = [
        'success' => 'boolean',
        'error' => 'string? - On failure: invalid_token, invalid_method, method_not_required, invalid_phone_number, sms_disabled, '
            . 'resend_too_soon, send_rate_limited, destination_rate_limited, too_many_attempts, sms_not_sent, email_not_sent, '
            . 'code_expired, invalid_code, phone_unavailable',
        'message' => 'string - In the user\'s language; can be shown as is',
        'retry_after' => 'integer? - Seconds to wait before the next try',
        'method' => 'string? - sms | email (send)',
        'destination' => 'string? - Masked phone or email the code went to (send)',
        'expires_in' => 'integer? - Seconds the code stays valid (send)',
        'resend_in' => 'integer? - Seconds before another code can be requested (send)',
        'attempts_left' => 'integer? - With invalid_code',
        'status' => 'string? - active (verify)',
        'user' => 'object? - Signed-in user with access_token (verify)',
    ];
    private const DOC_SIGNED_IN = [
        'success' => 'boolean',
        'status' => self::DOC_STATUS,
        'message' => 'string - In the user\'s language; can be shown as is',
        'approval_contact' => 'string? - Only with pending_approval: address to contact the administrator',
        'is_new_user' => 'boolean - Google/Apple only',
        'verification' => self::DOC_VERIFICATION,
        'user' => self::DOC_USER,
        'registration_required' => 'boolean - A required document is not accepted yet: show the "complete registration" step',
        'registration_items' => 'array - {key, label, url, required, accepted} per document',
    ];
    private const DOC_REFUSED = [
        'success' => 'boolean',
        'status' => self::DOC_STATUS,
        'message' => 'string',
        'approval_contact' => 'string?',
        'verification' => self::DOC_VERIFICATION,
        'errors' => 'object - Field => messages',
    ];
    private const DOC_ACCOUNT_EXISTS = [
        'success' => 'boolean',
        'status' => 'enum:account_exists',
        'message' => 'string - Sign in with the password, then link Google/Apple (`connect`)',
        'is_new_user' => 'boolean',
    ];
    private const DOC_FAILED = ['success' => 'boolean', 'message' => 'string', 'errors' => 'object - Field => messages'];
    private const DOC_KEY_ERRORS = ['key' => 'string', 'message' => 'string'];
    private const DOC_DONE = ['success' => 'boolean', 'message' => 'string'];
    private const DOC_SMS_RESULT = [
        'success' => 'boolean',
        'status' => 'enum:pending,unknown,already_verified,verified,not_sent,locked,expired,rejected',
        'error' => 'string? - Machine-readable reason on failure, e.g. resend_too_soon, invalid_code, sms_disabled',
        'message' => 'string - In the user\'s language; can be shown as is',
        'retry_after' => 'integer? - Seconds to wait before the next try',
        'expires_in' => 'integer? - Seconds the code stays valid',
        'tel_no' => 'string? - Only when verified',
        'sms_verified' => 'integer? - Only when verified',
    ];

    private const DOC_PROVIDER_PROOF = 'Accounts with a linked Google or Apple identity, however they were opened, may send `provider` '
        . '(the linked one) and a fresh `id_token` of that identity instead of the password: signed in again within the last 10 minutes.';

    private const DOC_IDENTITY_REFUSED = 'Wrong password (`invalid_password`), or the token is not a fresh one of the linked identity '
        . '(`identity_not_confirmed`).';

    private const DOC_EMAIL_CHANGE = [
        'success' => 'boolean',
        'status' => 'enum:pending,verified? - On success',
        'error' => 'string? - On failure: invalid_email, password_required, invalid_password, identity_not_confirmed, same_email, email_unavailable, '
            . 'resend_too_soon, send_rate_limited, too_many_attempts, email_not_sent, code_not_found, code_expired, invalid_code',
        'message' => 'string - In the user\'s language; can be shown as is',
        'retry_after' => 'integer? - Seconds to wait before the next try',
        'expires_in' => 'integer? - Seconds the code stays valid',
        'email' => 'string? - The new address, when changed',
    ];

    /**
     * API behaviors
     */
    public function behaviors()
    {
        $behaviors = parent::behaviors();
        
        // CORS support for mobile apps
        $behaviors['corsFilter'] = [
            'class' => Cors::class,
            'cors' => [
                'Origin' => ['*'],
                'Access-Control-Request-Method' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
                'Access-Control-Request-Headers' => ['*'],
                'Access-Control-Allow-Credentials' => true,
                'Access-Control-Max-Age' => 86400,
            ],
        ];

        // Content negotiation - always JSON
        $behaviors['contentNegotiator'] = [
            'class' => ContentNegotiator::class,
            'formats' => [
                'application/json' => Response::FORMAT_JSON,
            ],
        ];

        // profile: Bearer API key authentication; the `novavision login` CLI uses this
        $behaviors['authenticator'] = [
            'class' => HttpBearerAuth::class,
            'only' => [
                'profile', 'connect', 'disconnect', 'delete-account', 'request-sms-verification', 'verify-sms-verification',
                'request-email-change', 'verify-email-change',
            ],
        ];
        // The CORS preflight (OPTIONS) must be answered before authentication runs
        $behaviors = ['corsFilter' => $behaviors['corsFilter']] + $behaviors;

        // Rate limiting for API endpoints
        $behaviors['rateLimiter'] = [
            'class' => RateLimiter::class,
            'only' => ['login', 'signup', 'google-signin', 'apple-signin', 'request-password-reset', 'reset-password'],
        ];

        return $behaviors;
    }

    /**
     * Login with email and password
     * 
     * @return array
     */
    #[Doc\Operation(
        summary: 'Sign in with username or email and password',
        description: 'On success `status` is `active` and `user.access_token` is returned. An account that exists but is not active gets 403 with its '
            . '`status` (e.g. '
            . '`pending_approval`); no token is returned then.',
    )]
    #[Doc\Body(LoginForm::class, description: '`username` may also be the email address.')]
    #[Doc\Response(200, 'Signed in.', fields: self::DOC_SIGNED_IN)]
    #[Doc\Response(401, 'Wrong username or password.', fields: self::DOC_FAILED)]
    #[Doc\Response(403, 'Account not active, or API sign-in disabled by the administrator.', fields: self::DOC_REFUSED)]
    #[Doc\Response(429, 'Too many failed attempts from this address; locked for auth::lock_minutes.', fields: self::DOC_FAILED)]
    public function actionLogin()
    {
        if (!ApiAccess::loginAllowed()) {
            return $this->disabled(ApiAccess::LOGIN_DISABLED, ApiAccess::loginDisabledMessage());
        }
        $model = new LoginForm();

        if ($model->load(Yii::$app->request->getBodyParams(), '') && $model->login()) {
            return [
                'success' => true,
                'status' => AccountStatus::ACTIVE,
                'message' => 'Login successful',
                'user' => $this->userFields(Yii::$app->user->identity, true),
            ] + RegistrationRequirements::apiFields(Yii::$app->user->identity);
        }

        if ($model->isLocked()) {
            Yii::$app->response->statusCode = 429;
            return [
                'success' => false,
                'message' => 'Too many failed attempts',
                'errors' => $model->getErrors(),
            ];
        }
        if ($model->getAccountStatus() !== null) {
            Yii::$app->response->statusCode = 403;
            $message = (string) $model->getAccountMessage();
            $refused = ['success' => false] + $this->statusFields($model->getAccountStatus(), $message);
            // The password was correct: a sign-up still waiting for its code gets a new token to continue.
            if ($model->getAccountStatus() === AccountStatus::VERIFICATION_REQUIRED && $model->getAccountUser() !== null) {
                $refused['verification'] = SignupVerificationService::start($model->getAccountUser());
            }
            return $refused + ['errors' => ['password' => [$message]]];
        }

        Yii::$app->response->statusCode = 401;
        return [
            'success' => false,
            'message' => 'Invalid credentials',
            'errors' => $model->getErrors()
        ];
    }

    /**
     * Register new user.
     * The "invitation" body param is the invitation link's token (decision 28); signing up with the invited
     * address activates the account immediately.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Sign up',
        description: 'Depending on the site settings the new account is active at once (token returned) or `pending_approval` / `email_not_verified` (no '
            . 'token). '
            . 'Signing up with the address of an invitation (`invitation` = token from the invitation link) activates the account immediately.',
    )]
    #[Doc\Body(SignupForm::class, exclude: ['verifyCode'])]
    #[Doc\Response(200, 'Account created.', fields: self::DOC_SIGNED_IN)]
    #[Doc\Response(403, 'API sign-up disabled by the administrator.', fields: self::DOC_REFUSED)]
    #[Doc\Response(422, 'Validation failed.', fields: self::DOC_FAILED)]
    public function actionSignup()
    {
        if (!ApiAccess::signupAllowed()) {
            return $this->disabled(ApiAccess::SIGNUP_DISABLED, ApiAccess::signupDisabledMessage());
        }
        $model = new SignupForm();

        if ($model->load(Yii::$app->request->getBodyParams(), '') && ($user = $model->signup(false))) {
            if ((int) $user->status === User::STATUS_ACTIVE && SignupVerificationService::appliesToSignup($model->invitationMatched())) {
                return [
                    'success' => true,
                    'status' => AccountStatus::VERIFICATION_REQUIRED,
                    'message' => AccountStatus::inactiveMessage($user),
                    'verification' => SignupVerificationService::start($user),
                    'user' => $this->userFields($user, false),
                ];
            }
            if ((int) $user->status !== User::STATUS_ACTIVE) {
                return ['success' => true] + $this->inactiveFields($user) + ['user' => $this->userFields($user, false)];
            }

            Yii::$app->user->login($user, 3600 * 24 * 30);

            return [
                'success' => true,
                'status' => AccountStatus::ACTIVE,
                'message' => 'Registration successful',
                'user' => $this->userFields($user, true),
            ] + RegistrationRequirements::apiFields($user);
        }

        Yii::$app->response->statusCode = 422;
        return [
            'success' => false,
            'message' => 'Registration failed',
            'errors' => $model->getErrors()
        ];
    }

    /**
     * Google Sign-In with ID Token
     * Supports Web, Android and iOS client IDs
     * 
     * @return array
     */
    #[Doc\Operation(
        summary: 'Sign in or sign up with Google',
        description: 'Send the ID token from Google Sign-In (web, Android or iOS client). A new account follows the site\'s approval setting, so it may '
            . 'come back as '
            . '`pending_approval` without a token. If an account with this email already exists and Google is not linked to it, the answer is 409 '
            . '`account_exists`: the user signs in with the password and links Google with `connect`; later Google sign-ins go straight through.',
    )]
    #[Doc\Body(fields: ['id_token' => 'string - Google ID token'], required: ['id_token'])]
    #[Doc\Response(200, 'Signed in, or a new account was created.', fields: self::DOC_SIGNED_IN)]
    #[Doc\Response(400, 'id_token missing.', fields: self::DOC_DONE)]
    #[Doc\Response(401, 'Invalid token.', fields: self::DOC_DONE)]
    #[Doc\Response(403, 'Account not active, email not verified by Google, or sign-in/sign-up disabled.', fields: self::DOC_REFUSED)]
    #[Doc\Response(409, 'An account with this email exists; sign in with the password and link it.', fields: self::DOC_ACCOUNT_EXISTS)]
    public function actionGoogleSignin()
    {
        if (!ApiAccess::loginAllowed()) {
            return $this->disabled(ApiAccess::LOGIN_DISABLED, ApiAccess::loginDisabledMessage());
        }
        $idToken = Yii::$app->request->getBodyParam('id_token');
        if (empty($idToken)) {
            Yii::$app->response->statusCode = 400;
            return [
                'success' => false,
                'message' => 'ID token is required'
            ];
        }

        try {
            $userData = $this->verifyGoogleIdToken($idToken);

            if (!$userData) {
                Yii::$app->response->statusCode = 401;
                return [
                    'success' => false,
                    'message' => 'Invalid Google ID token'
                ];
            }

            return $this->processOAuthAuthentication($userData, 'Google');

        } catch (Exception $e) {
            Yii::error('Google ID token API error: ' . $e->getMessage(), 'oauth');
            Yii::$app->response->statusCode = 500;
            return [
                'success' => false,
                'message' => 'Authentication failed'
            ];
        }
    }

    /**
     * Apple Sign-In with ID Token
     * 
     * @return array
     */
    #[Doc\Operation(
        summary: 'Sign in or sign up with Apple',
        description: 'Send the identity token from Sign in with Apple. On the first sign-in Apple also gives the name; pass it in `user`. '
            . 'An existing account that Apple is not linked to answers 409 `account_exists`, as with Google.',
    )]
    #[Doc\Body(fields: [
        'id_token' => 'string - Apple identity token',
        'user' => [
            'type' => 'object',
            'description' => 'First sign-in only, as Apple returns it (object or JSON string): `{"name": {"firstName": "...", "lastName": "..."}}`',
        ],
    ], required: ['id_token'])]
    #[Doc\Response(200, 'Signed in, or a new account was created.', fields: self::DOC_SIGNED_IN)]
    #[Doc\Response(400, 'id_token missing.', fields: self::DOC_DONE)]
    #[Doc\Response(401, 'Invalid token.', fields: self::DOC_DONE)]
    #[Doc\Response(403, 'Account not active or sign-in/sign-up disabled.', fields: self::DOC_REFUSED)]
    #[Doc\Response(409, 'An account with this email exists; sign in with the password and link it.', fields: self::DOC_ACCOUNT_EXISTS)]
    public function actionAppleSignin()
    {
        if (!ApiAccess::loginAllowed()) {
            return $this->disabled(ApiAccess::LOGIN_DISABLED, ApiAccess::loginDisabledMessage());
        }
        $idToken = Yii::$app->request->getBodyParam('id_token');
        $userParam = Yii::$app->request->getBodyParam('user');
        
        if (empty($idToken)) {
            Yii::$app->response->statusCode = 400;
            return [
                'success' => false,
                'message' => 'ID token is required'
            ];
        }

        try {
            $userData = $this->processAppleIdToken($idToken, $userParam);
            
            if (!$userData) {
                Yii::$app->response->statusCode = 401;
                return [
                    'success' => false,
                    'message' => 'Invalid Apple ID token'
                ];
            }

            return $this->processOAuthAuthentication($userData, 'Apple');

        } catch (Exception $e) {
            Yii::error('Apple ID token API error: ' . $e->getMessage(), 'oauth');
            Yii::$app->response->statusCode = 500;
            return [
                'success' => false,
                'message' => 'Authentication failed'
            ];
        }
    }

    /**
     * Link Google/Apple to the signed-in account (decision 2026-11-04): the mobile counterpart of the profile's [Link].
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Link Google or Apple to my account',
        description: 'Send the ID token from Google Sign-In or Sign in with Apple while signed in (Bearer). Afterwards `google-signin` / `apple-signin` '
            . 'signs in to this account. An account has at most one Google and one Apple identity.',
    )]
    #[Doc\Body(
        fields: ['provider' => 'enum:google,apple', 'id_token' => 'string - Google ID token or Apple identity token'],
        required: ['provider', 'id_token'],
    )]
    #[Doc\Response(200, 'Linked.', fields: self::DOC_DONE)]
    #[Doc\Response(400, 'provider or id_token missing.', fields: self::DOC_DONE)]
    #[Doc\Response(401, 'Invalid token.', fields: self::DOC_DONE)]
    #[Doc\Response(409, 'The identity is linked to another account, or another identity of this provider is linked.', fields: [
        'success' => 'boolean',
        'status' => 'enum:identity_taken,provider_linked',
        'message' => 'string',
    ])]
    public function actionConnect()
    {
        $provider = (string) Yii::$app->request->getBodyParam('provider', '');
        $idToken = (string) Yii::$app->request->getBodyParam('id_token', '');
        if (!in_array($provider, [OAuthLink::GOOGLE, OAuthLink::APPLE], true) || $idToken === '') {
            Yii::$app->response->statusCode = 400;
            return ['success' => false, 'message' => 'provider and id_token are required'];
        }

        try {
            $userData = $provider === OAuthLink::GOOGLE ? $this->verifyGoogleIdToken($idToken) : $this->processAppleIdToken($idToken, null, false);
        } catch (Exception $e) {
            Yii::error('OAuth connect API error: ' . $e->getMessage(), 'oauth');
            $userData = false;
        }
        $identity = $userData ? OAuthLink::identityOf($userData) : null;
        if ($identity === null || $identity[0] !== $provider) {
            Yii::$app->response->statusCode = 401;
            return ['success' => false, 'message' => 'Invalid ' . OAuthLink::label($provider) . ' ID token'];
        }
        $error = OAuthLink::link((int) Yii::$app->user->id, $provider, $identity[1], $userData['email'] ?? null);
        if ($error !== null) {
            Yii::$app->response->statusCode = 409;
            return ['success' => false, 'status' => $error, 'message' => OAuthLink::errorMessage($error, $provider)];
        }

        return [
            'success' => true,
            'message' => Module::t('{provider} is now linked to your account.', ['provider' => OAuthLink::label($provider)]),
        ];
    }

    /**
     * Remove a linked Google/Apple identity from the signed-in account.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Unlink Google or Apple from my account',
        description: 'Signed in (Bearer). Unlinking an identity that is not linked is not an error.',
    )]
    #[Doc\Body(fields: ['provider' => 'enum:google,apple'], required: ['provider'])]
    #[Doc\Response(200, 'Unlinked.', fields: self::DOC_DONE)]
    #[Doc\Response(400, 'provider missing.', fields: self::DOC_DONE)]
    public function actionDisconnect()
    {
        $provider = (string) Yii::$app->request->getBodyParam('provider', '');
        if (!in_array($provider, [OAuthLink::GOOGLE, OAuthLink::APPLE], true)) {
            Yii::$app->response->statusCode = 400;
            return ['success' => false, 'message' => 'provider is required'];
        }
        OAuthLink::unlink((int) Yii::$app->user->id, $provider);

        return [
            'success' => true,
            'message' => Module::t('{provider} is no longer linked to your account.', ['provider' => OAuthLink::label($provider)]),
        ];
    }

    /**
     * Get current user profile
     * 
     * @return array
     */
    #[Doc\Operation(summary: 'My profile', description: 'The signed-in user. Also used by the `novavision login` CLI to check a token.', method: 'GET')]
    #[Doc\Response(200, 'The user.', fields: ['success' => 'boolean', 'user' => [
        'id' => 'integer', 'email' => 'string', 'username' => 'string', 'first_name' => 'string?', 'last_name' => 'string?',
        'created_at' => 'string', 'updated_at' => 'string',
        'tel_no' => 'string? - E.164 phone number', 'sms_verified' => 'integer - 10 = the phone number was confirmed by SMS, 20 = not confirmed',
        'linked_providers' => 'array - Linked sign-in providers (`google`, `apple`); with `apple`, account deletion asks Apple for a fresh code',
        'confirm_provider' => 'enum:google,apple? - The provider a phone/email change accepts instead of the password (a linked '
            . 'one, Google first); null: the password is asked',
        'confirm_providers' => 'array - Every provider a phone/email change or account deletion accepts instead of the password '
            . '(linked and enabled: `google`, `apple`); empty: the password is asked',
    ]])]
    public function actionProfile()
    {
        if (Yii::$app->user->isGuest) {
            Yii::$app->response->statusCode = 401;
            return [
                'success' => false,
                'message' => 'Authentication required'
            ];
        }

        $user = Yii::$app->user->identity;
        
        return [
            'success' => true,
            'user' => [
                'id' => $user->id,
                'email' => $user->email,
                'username' => $user->username,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'created_at' => $user->date_create,
                'updated_at' => $user->date_update,
                'tel_no' => $user->tel_no,
                'sms_verified' => (int) $user->sms_verified,
                'linked_providers' => array_keys(OAuthLink::identities((int) $user->id_user)),
                'confirm_provider' => IdentityConfirmation::provider((int) $user->id_user),
                'confirm_providers' => IdentityConfirmation::providers((int) $user->id_user),
            ]
        ];
    }

    /**
     * Send a 6-digit SMS code to a phone number of the signed-in user (SmsVerificationService::requestCode).
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Send an SMS verification code',
        description: 'Signed in (Bearer). Adds or changes the phone number: the account password is required, then a 6-digit code '
            . 'valid for 5 minutes goes to `tel_no`. A wrong password counts as a wrong code (5 lock for 15 minutes). '
            . self::DOC_PROVIDER_PROOF . ' The same answer is returned when the number belongs to another account (no '
            . 'SMS is sent then). Off unless the administrator enables SMS (`sms_disabled`).',
    )]
    #[Doc\Body(
        fields: [
            'tel_no' => 'string - E.164 phone number, e.g. +905551234567',
            'password' => 'string? - The account password; or send provider and id_token',
            'provider' => 'enum:google,apple? - With id_token, instead of password',
            'id_token' => 'string? - Fresh Google ID token or Apple identity token of the identity linked to the account',
        ],
        required: ['tel_no'],
    )]
    #[Doc\Response(200, 'Code sent, delivery uncertain, or the number is already verified.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(400, 'tel_no missing, or neither password nor provider token sent (`password_required`).', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(403, self::DOC_IDENTITY_REFUSED, fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(422, 'Invalid phone number.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(429, 'Wait before the next code, hourly limit reached or locked after wrong codes.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(503, 'SMS is disabled or the message could not be sent.', fields: self::DOC_SMS_RESULT)]
    public function actionRequestSmsVerification()
    {
        $telNo = Yii::$app->request->getBodyParam('tel_no');
        if (!is_string($telNo) || trim($telNo) === '') {
            Yii::$app->response->statusCode = 400;
            return [
                'success' => false,
                'error' => 'tel_no_required',
                'message' => 'Telephone number (tel_no) is required',
            ];
        }

        return $this->contactChange(static function ($password, bool $confirmed) use ($telNo) {
            return (new SmsVerificationService())->requestCode(trim($telNo), $password, $confirmed);
        });
    }

    /**
     * Check the SMS code; on success the number is saved on the signed-in user as verified.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Confirm the SMS verification code',
        description: 'Signed in (Bearer). On success the number is saved as the user\'s `tel_no` with `sms_verified` = 10 and the '
            . 'account email is told about the change. Five wrong codes lock verification for 15 minutes.',
    )]
    #[Doc\Body(fields: ['code' => 'string - The 6-digit code from the SMS'], required: ['code'])]
    #[Doc\Response(200, 'Verified.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(400, 'code missing.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(422, 'Wrong or expired code, or the number cannot be verified.', fields: self::DOC_SMS_RESULT)]
    #[Doc\Response(429, 'Locked after too many wrong codes.', fields: self::DOC_SMS_RESULT)]
    public function actionVerifySmsVerification()
    {
        $code = Yii::$app->request->getBodyParam('code');
        if (!is_string($code) || trim($code) === '') {
            Yii::$app->response->statusCode = 400;
            return [
                'success' => false,
                'error' => 'code_required',
                'message' => 'Verification code (code) is required',
            ];
        }

        return $this->smsResult((new SmsVerificationService())->verifyCode(trim($code)));
    }

    /**
     * Step 1 of an email change (EmailChangeService::requestCode).
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Request an email change',
        description: 'Signed in (Bearer). The account password and the new address are required; a 6-digit code valid for 5 minutes '
            . 'goes to the new address. The email does not change until the code is confirmed. A wrong password counts as a wrong '
            . 'code (5 lock for 15 minutes). ' . self::DOC_PROVIDER_PROOF,
    )]
    #[Doc\Body(fields: [
        'email' => 'string - The new email address',
        'password' => 'string? - The account password; or send provider and id_token',
        'provider' => 'enum:google,apple? - With id_token, instead of password',
        'id_token' => 'string? - Fresh Google ID token or Apple identity token of the identity linked to the account',
    ], required: ['email'])]
    #[Doc\Response(200, 'Code sent to the new address.', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(400, 'Neither password nor provider token sent (`password_required`).', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(403, self::DOC_IDENTITY_REFUSED, fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(422, 'Invalid address, the current address, or an address of another account.', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(429, 'Too soon, hourly limit reached or locked after wrong attempts.', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(503, 'The email could not be sent.', fields: self::DOC_EMAIL_CHANGE)]
    public function actionRequestEmailChange()
    {
        $email = Yii::$app->request->getBodyParam('email');

        return $this->contactChange(static function ($password, bool $confirmed) use ($email) {
            return (new EmailChangeService())->requestCode($email, $password, $confirmed);
        });
    }

    /**
     * Step 2 of an email change (EmailChangeService::verifyCode).
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Confirm the email change',
        description: 'Signed in (Bearer). A correct code saves the new address as verified and tells the old address about the change. '
            . 'Five wrong codes lock for 15 minutes.',
    )]
    #[Doc\Body(fields: ['code' => 'string - The 6-digit code from the email'], required: ['code'])]
    #[Doc\Response(200, 'Email changed.', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(422, 'Wrong or expired code, no code requested, or the address was taken meanwhile.', fields: self::DOC_EMAIL_CHANGE)]
    #[Doc\Response(429, 'Locked after too many wrong attempts.', fields: self::DOC_EMAIL_CHANGE)]
    public function actionVerifyEmailChange()
    {
        $code = Yii::$app->request->getBodyParam('code');

        return $this->smsResult((new EmailChangeService())->verifyCode(is_string($code) ? trim($code) : $code));
    }

    /**
     * Send the sign-up code by SMS or email (SignupVerificationService::send). No Bearer: the account is not active yet.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Send the sign-up verification code',
        description: 'For an account whose sign-up or login answered `verification_required`. `method` is one of '
            . '`verification.remaining`: `email` (the sign-up address) or `sms` (with `tel_no`). A 6-digit code valid for 5 minutes '
            . 'is sent; a new one can be requested after 60 s, at most 5 an hour. When the number belongs to another account the '
            . 'answer is the same but no SMS is sent.',
    )]
    #[Doc\Body(
        fields: [
            'token' => 'string - verification.token from sign-up or login',
            'method' => 'string - sms | email',
            'tel_no' => 'string? - E.164 phone number, required for sms, e.g. +905551234567',
        ],
        required: ['token', 'method'],
    )]
    #[Doc\Response(200, 'Code sent.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(401, 'Token unknown or expired: sign in again.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(422, 'Invalid method or phone number.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(429, 'Too soon, hourly limit reached or locked after wrong codes.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(503, 'SMS disabled, or the SMS/email could not be sent.', fields: self::DOC_SIGNUP_CODE)]
    public function actionSignupVerificationSend()
    {
        $request = Yii::$app->request;
        $telNo = $request->getBodyParam('tel_no');

        return $this->smsResult((new SignupVerificationService())->send(
            $request->getBodyParam('token'),
            $request->getBodyParam('method'),
            is_string($telNo) ? trim($telNo) : $telNo
        ));
    }

    /**
     * Confirm the sign-up code; on success the account is active and signed in.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Confirm the sign-up verification code',
        description: 'A correct code marks its channel as verified (`tel_no` + `sms_verified`, or the email). While another required '
            . 'channel remains the answer is `verification_required` with `verification.remaining` and the same token; after the last '
            . 'one the account is active and the user comes with `access_token`. Five wrong codes lock for 15 minutes.',
    )]
    #[Doc\Body(fields: ['token' => 'string - verification.token', 'code' => 'string - The 6-digit code'], required: ['token', 'code'])]
    #[Doc\Response(200, 'Verified and signed in.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(401, 'Token unknown or expired: sign in again.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(422, 'Wrong or expired code, or the number cannot be used.', fields: self::DOC_SIGNUP_CODE)]
    #[Doc\Response(429, 'Locked after too many wrong codes.', fields: self::DOC_SIGNUP_CODE)]
    public function actionSignupVerificationVerify()
    {
        $request = Yii::$app->request;
        $code = $request->getBodyParam('code');
        $result = (new SignupVerificationService())->verify($request->getBodyParam('token'), is_string($code) ? trim($code) : $code);
        if (empty($result['success'])) {
            return $this->smsResult($result);
        }

        $user = $result['user'];
        if (!empty($result['remaining'])) {
            return [
                'success' => true,
                'status' => AccountStatus::VERIFICATION_REQUIRED,
                'message' => Module::t('Verified. Now confirm the remaining step.'),
                'verification' => ['remaining' => $result['remaining']],
                'user' => $this->userFields($user, false),
            ];
        }
        if (empty($result['active'])) {
            return ['success' => true] + $this->inactiveFields($user) + ['user' => $this->userFields($user, false)];
        }
        Yii::$app->user->login($user, 3600 * 24 * 30);

        return [
            'success' => true,
            'status' => AccountStatus::ACTIVE,
            'message' => Module::t('Your account is verified.'),
            'user' => $this->userFields($user, true),
        ] + RegistrationRequirements::apiFields($user);
    }

    /**
     * Moves the service's http_status into the response status code.
     */
    private function smsResult(array $result): array
    {
        if (empty($result['success'])) {
            Yii::$app->response->statusCode = (int) ($result['http_status'] ?? 422);
        }
        unset($result['http_status']);

        return $result;
    }

    /**
     * The signed-in user permanently deletes their own account (in-app account deletion, required by the app
     * stores; usable by any client). The account is emptied and closed through UserDeleter::anonymize: sign-in data,
     * memberships and other personal records are deleted in one transaction, while the work left in workspaces stays.
     * The access token alone is not enough: the user proves who they are again with the password or a fresh
     * Google/Apple ID token.
     *
     * @return array
     */
    #[Doc\Operation(
        summary: 'Delete my account',
        description: 'Signed in (Bearer). Permanently closes the account: name, email, phone, sign-in methods, sessions, workspace '
            . 'memberships and roles are deleted and the access token stops working; this cannot be undone. Apps, datasets and other work '
            . 'the user created in workspaces are not deleted. Ask the user to confirm first and send `confirm: true`, together with a proof '
            . 'of identity: `password`, or (accounts with a linked Google/Apple) `provider` and a fresh `id_token` as in the phone '
            . 'change. If the user '
            . 'owns a workspace that has other members the answer is 422 with the reason and nothing changes. If Apple is linked, also send '
            . 'the `authorizationCode` of the fresh Sign in with Apple as `apple_authorization_code` (valid for about 5 minutes): the '
            . 'app\'s Apple tokens are then revoked, as Apple requires. A failed revoke does not stop the deletion; `apple_revoked` '
            . 'tells the result.',
    )]
    #[Doc\Body(fields: [
        'confirm' => 'boolean - Must be true',
        'password' => 'string? - The account password; or send provider and id_token',
        'provider' => 'enum:google,apple? - With id_token, instead of password',
        'id_token' => 'string? - Fresh Google ID token or Apple identity token of the identity linked to the account',
        'apple_authorization_code' => 'string? - Fresh authorization code from Sign in with Apple; only when Apple is linked',
    ], required: ['confirm'])]
    #[Doc\Response(200, 'Account deleted.', fields: [
        'success' => 'boolean',
        'message' => 'string',
        'apple_revoked' => 'boolean? - Only when Apple was linked: whether Apple confirmed revoking the tokens',
    ])]
    #[Doc\Response(400, 'confirm missing or not true.', fields: self::DOC_DONE)]
    #[Doc\Response(401, 'Not signed in.', fields: self::DOC_DONE)]
    #[Doc\Response(403, 'Identity not confirmed: password or ID token missing or wrong.', fields: self::DOC_DONE)]
    #[Doc\Response(422, 'The account cannot be deleted as is; the message says why (can be shown as is).', fields: self::DOC_DONE)]
    #[Doc\Response(500, 'Unexpected error; nothing was deleted.', fields: self::DOC_DONE)]
    public function actionDeleteAccount()
    {
        $confirm = Yii::$app->request->getBodyParam('confirm');
        if (!in_array($confirm, [true, 1, '1', 'true'], true)) {
            Yii::$app->response->statusCode = 400;
            return ['success' => false, 'message' => Module::t('To delete your account, send confirm: true.')];
        }

        $user = Yii::$app->user->identity;
        $idUser = (int) $user->id_user;
        $username = (string) $user->username;
        if (!$this->identityConfirmed($user)) {
            AuthLogger::record(AuthLog::EVENT_ACCOUNT_DELETE, [
                'result' => AuthLog::RESULT_ERROR,
                'method' => null,
                'reason' => 'identity_not_confirmed',
                'id_user' => $idUser,
                'username' => $username,
            ]);
            Yii::$app->response->statusCode = 403;
            return [
                'success' => false,
                'message' => Module::t('Confirm your identity to delete your account: send your password, or sign in with Google or Apple again.'),
            ];
        }

        $appleLinked = isset(OAuthLink::identities($idUser)[OAuthLink::APPLE]);
        $appleCode = trim((string) Yii::$app->request->getBodyParam('apple_authorization_code', ''));

        try {
            UserDeleter::anonymize($idUser);
        } catch (UserDeleteException $e) {
            Yii::$app->response->statusCode = 422;
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            Yii::error('Account delete failed for user ' . $idUser . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString(), __METHOD__);
            Yii::$app->response->statusCode = 500;
            return ['success' => false, 'message' => Module::t('Your account could not be deleted. Please try again later.')];
        }

        AuthLogger::record(AuthLog::EVENT_ACCOUNT_DELETE, [
            'method' => null,
            'id_user' => $idUser,
            'username' => $username,
        ]);

        $response = ['success' => true, 'message' => Module::t('Your account has been deleted.')];
        if ($appleLinked) {
            if ($appleCode === '') {
                Yii::warning('Account ' . $idUser . ' deleted without apple_authorization_code; Apple tokens not revoked', __METHOD__);
            }
            $response['apple_revoked'] = $appleCode !== '' && AppleTokenRevoker::revoke($appleCode);
        }

        return $response;
    }

    /**
     * Whether the request proves again who the signed-in user is: the account password, or a fresh ID token of a
     * Google/Apple identity that is linked to this account.
     */
    private function identityConfirmed(User $user): bool
    {
        $password = (string) Yii::$app->request->getBodyParam('password', '');
        if ($password !== '') {
            return $this->passwordConfirmed($user, $password);
        }

        return $this->providerConfirmed($user) === true;
    }

    // null when no Google/Apple proof was sent: the service then asks for the password as before.
    private function providerConfirmed(User $user): ?bool
    {
        $request = Yii::$app->request;
        $provider = (string) $request->getBodyParam('provider', '');
        $idToken = (string) $request->getBodyParam('id_token', '');
        if ($provider === '' && $idToken === '') {
            return null;
        }

        return IdentityConfirmation::byProviderToken($user, $provider, $idToken);
    }

    /**
     * A password still goes to the service, which counts wrong ones; only without it does a Google/Apple proof count.
     *
     * @param callable $request function ($password, bool $confirmed): array
     */
    private function contactChange(callable $request): array
    {
        $user = Yii::$app->user->identity;
        $password = Yii::$app->request->getBodyParam('password');
        if (is_string($password) && $password !== '') {
            return $this->smsResult($request($password, false));
        }
        $confirmed = $this->providerConfirmed($user);
        if ($confirmed === false) {
            Yii::$app->response->statusCode = 403;
            return [
                'success' => false,
                'error' => 'identity_not_confirmed',
                'message' => Module::t('Sign in with Google or Apple again to confirm it is you.'),
            ];
        }

        return $this->smsResult($request($password, $confirmed === true));
    }

    /**
     * The password check of account deletion, behind the same lock as login (LoginThrottle): guessing here locks
     * the account exactly as guessing at the login does.
     */
    private function passwordConfirmed(User $user, string $password): bool
    {
        $name = (string) $user->username;
        $ip = LoginThrottle::requestIp();
        if (LoginThrottle::lockedFor($name, $user, $ip) > 0 || !LoginThrottle::reserve($name, $user, $ip)) {
            AuthLogger::failed($name, $user, AuthLog::REASON_LOCKED, AuthLog::METHOD_PASSWORD);
            return false;
        }
        try {
            $valid = !ProviderAccount::corporateOnly($user) && $user->validatePassword($password);
        } catch (\Throwable $e) {
            $valid = false;
        }
        if (!$valid) {
            AuthLogger::failed($name, $user, AuthLog::REASON_WRONG_PASSWORD, AuthLog::METHOD_PASSWORD);
            return false;
        }
        LoginThrottle::succeeded($name, $user, $ip);

        return true;
    }

    /**
     * Request password reset - sends email with reset token
     * 
     * @return array
     */
    #[Doc\Operation(
        summary: 'Request a password reset email',
        description: 'Sends a link with a reset token to the address. The same message is returned whether or not the address has an account.',
    )]
    #[Doc\Body(PasswordResetRequestForm::class)]
    #[Doc\Response(200, 'Email sent (or nothing to send).', fields: self::DOC_DONE)]
    #[Doc\Response(422, 'Invalid email.', fields: self::DOC_KEY_ERRORS, list: true)]
    public function actionRequestPasswordReset()
    {
        $model = new PasswordResetRequestForm();
        
        if ($model->load(Yii::$app->request->getBodyParams(), '')) {
            if ($model->validate()) {
                if ($model->request()) {
                    return [
                        'message' => PasswordResetRequestForm::sentMessage(),
                        'success' => true
                    ];
                } else {
                    return RestHelper::error(['PasswordReset' => 'Sorry, we are unable to reset password for the provided email address.']);
                }
            } else {
                return RestHelper::modelError($model);
            }
        } else {
            return RestHelper::error(['PasswordResetRequest' => 'Email (email) is required.']);
        }
    }

    /**
     * Reset password with token and new password
     * 
     * @return array
     */
    #[Doc\Operation(summary: 'Set a new password', description: '`token` is the one in the reset link.')]
    #[Doc\Body(fields: ['token' => 'string - Token from the reset email', 'password' => 'string - At least 12 characters, not easy to guess'], required: ['token', 'password'])]
    #[Doc\Response(200, 'Password changed.', fields: self::DOC_DONE)]
    #[Doc\Response(422, 'Missing or invalid token or password.', fields: self::DOC_KEY_ERRORS, list: true)]
    public function actionResetPassword()
    {
        $bodyParams = Yii::$app->request->getBodyParams();
        $token = $bodyParams['token'] ?? null;
        $password = $bodyParams['password'] ?? null;

        if (!$token) {
            return RestHelper::error(['ResetPassword' => 'Token (token) is required.']);
        }

        if (!$password) {
            return RestHelper::error(['ResetPassword' => 'Password (password) is required.']);
        }

        try {
            $model = new ResetPasswordForm($token);
        } catch (InvalidParamException $e) {
            return RestHelper::error(['ResetPassword' => $e->getMessage()]);
        }

        $model->password = $password;
        if ($model->validate() && $model->resetPassword()) {
            return [
                'message' => 'New password saved successfully.',
                'success' => true
            ];
        } else {
            return RestHelper::modelError($model);
        }
    }

    /**
     * Process Apple ID Token
     * 
     * @param string $idToken
     * @param mixed $userParam
     * @return array|false
     */
    private function verifyGoogleIdToken(string $idToken)
    {
        return IdentityConfirmation::googleUserData($idToken);
    }

    private function processAppleIdToken($idToken, $userParam = null, bool $requireEmail = true)
    {
        return IdentityConfirmation::appleUserData($idToken, $userParam, $requireEmail);
    }

    /**
     * Sign in or sign up via Google/Apple (OAuthAccount). A new account follows the auth::user_status setting;
     * an inactive account is never signed in and gets no access_token. A newly created account returns 200 +
     * "pending_approval"; an existing inactive account returns 403.
     *
     * @param array $userData
     * @param string $provider
     * @return array
     */
    private function processOAuthAuthentication($userData, $provider)
    {
        $account = OAuthAccount::resolve($userData, ApiAccess::signupAllowed());
        $user = $account->user;
        if ($user === null && $account->reason === OAuthAccount::REASON_ACCOUNT_EXISTS) {
            $email = (string) ($userData['email'] ?? '');
            AuthLogger::providerFailed($provider, $email, null, AuthLog::REASON_ACCOUNT_EXISTS);
            Yii::$app->response->statusCode = 409;
            return [
                'success' => false,
                'status' => OAuthAccount::REASON_ACCOUNT_EXISTS,
                'message' => (string) $account->message,
                'is_new_user' => false,
            ];
        }
        $refusals = [
            OAuthAccount::REASON_CORPORATE_ONLY => OAuthAccount::REASON_CORPORATE_ONLY,
            OAuthAccount::REASON_EMAIL_NOT_VERIFIED => OAuthAccount::REASON_EMAIL_NOT_VERIFIED,
            OAuthAccount::REASON_SIGNUP_DISABLED => ApiAccess::SIGNUP_DISABLED,
        ];
        if ($user === null && isset($refusals[$account->reason])) {
            Yii::$app->response->statusCode = 403;
            return [
                'success' => false,
                'status' => $refusals[$account->reason],
                'message' => (string) $account->message,
                'errors' => $account->errors,
                'is_new_user' => false,
            ];
        }
        if ($user === null) {
            Yii::$app->response->statusCode = 500;
            return [
                'success' => false,
                'message' => 'Failed to create user account',
                'errors' => $account->errors,
            ];
        }

        if ((int) $user->status !== User::STATUS_ACTIVE) {
            AuthLogger::providerFailed($provider, (string) $user->email, $user, AccountStatus::of($user));
            if (!$account->isNew) {
                Yii::$app->response->statusCode = 403;
                return ['success' => false] + $this->inactiveFields($user) + ['is_new_user' => false];
            }
            return ['success' => true] + $this->inactiveFields($user)
                + ['is_new_user' => true, 'user' => $this->userFields($user, false)];
        }

        Yii::$app->user->login($user, 3600 * 24 * 30);

        return [
            'success' => true,
            'status' => AccountStatus::ACTIVE,
            'message' => $account->isNew ? 'Account created and logged in with ' . $provider : 'Login successful with ' . $provider,
            'is_new_user' => $account->isNew,
            'user' => $this->userFields($user, true),
        ] + RegistrationRequirements::apiFields($user);
    }

    /**
     * API signup or login disabled via setting (decision 18): 403 + machine-readable status + message.
     */
    private function disabled(string $status, string $message): array
    {
        Yii::$app->response->statusCode = 403;

        return ['success' => false, 'status' => $status, 'message' => $message];
    }

    /**
     * Response fields for an inactive account (see statusFields).
     */
    private function inactiveFields(User $user): array
    {
        return $this->statusFields(AccountStatus::of($user), AccountStatus::inactiveMessage($user));
    }

    /**
     * Machine-readable status (AccountStatus constants) and the user-facing message. A pending account also
     * returns auth::approval_contact (null if empty); the message already includes that address.
     */
    private function statusFields(string $status, string $message): array
    {
        $fields = ['status' => $status, 'message' => $message];
        if ($status === AccountStatus::PENDING_APPROVAL) {
            $fields['approval_contact'] = AccountStatus::approvalContact();
        }

        return $fields;
    }

    /**
     * User fields in the response; access_token is only included for an active account that is signed in.
     */
    private function userFields(User $user, bool $withToken): array
    {
        $fields = [
            'id' => $user->id,
            'email' => $user->email,
            'username' => $user->username,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
        ];
        if ($withToken) {
            $fields['access_token'] = $user->access_token;
        }

        return $fields;
    }
}
