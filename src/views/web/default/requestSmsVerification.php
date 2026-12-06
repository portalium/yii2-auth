<?php

use yii\helpers\Html;
use portalium\auth\Module;
use portalium\auth\components\OAuthLink;
use portalium\auth\bundles\AuthAsset;
use portalium\theme\bundles\IconAsset;
use portalium\user\models\User;

/* @var $this yii\web\View */
/* @var $user portalium\user\models\User */
/* @var $prefillPhone string */
/* @var $available bool */
/* @var $identityConfirmed bool signed in again with the linked Google/Apple identity: no password asked */
/* @var $provider string|null the provider the account was opened with, offered instead of the password */

$this->title = Module::t('Verify Phone Number');

AuthAsset::register($this);
$iconBundle = IconAsset::register($this);

$_appTitle = Html::encode(Yii::$app->setting->getValue('app::title') ?? 'Portalium');

try {
    $_layout = Yii::$app->setting->getValue('auth::layout_style') ?? 'split';
} catch (\Exception $e) {
    $_layout = 'split';
}

$_alreadyVerified = (int) $user->sms_verified === User::SMS_VERIFY && (string) $user->tel_no !== '';
$_canSend = $available;
$_single = $_layout === 'single';
$_p = $_single ? 'auth-sl-' : 'auth-';
$_footer = $_single ? 'auth-sl-footer-text' : 'auth-footer';
?>

<?php ob_start(); ?>
<?= $this->render('_flash') ?>
<?php if (!$available) : ?>
    <div class="alert alert-warning py-2 mb-2 small"><?= Html::encode(Module::t('SMS verification is not available.')) ?></div>
<?php endif; ?>
<?php if ($_alreadyVerified) : ?>
    <div class="alert alert-info py-2 mb-2 small">
        <?= Html::encode(Module::t('Your phone number is already verified.')) ?>
        <strong><?= Html::encode($user->tel_no) ?></strong>
    </div>
<?php endif; ?>

<?= Html::beginForm(['/auth/default/request-sms-verification'], 'post', ['id' => 'request-sms-form']) ?>
<div class="<?= $_p ?>field mb-2">
    <label class="<?= $_p ?>label" for="tel_no"><?= Html::encode(Module::t('Phone Number')) ?></label>
    <?= Html::input('tel', 'tel_no', $prefillPhone, [
        'id' => 'tel_no',
        'class' => $_p . 'input',
        'placeholder' => '+905551234567',
        'autocomplete' => 'tel',
        'maxlength' => 16,
        'required' => true,
    ]) ?>
    <div class="form-text small text-muted auth-sms-hint"><?= Html::encode(Module::t('Use the international format, e.g. +905551234567')) ?></div>
</div>
<?php if ($identityConfirmed) : ?>
    <div class="alert alert-info py-2 mb-2 small"><?= Html::encode(Module::t('Your identity is confirmed. No password is needed.')) ?></div>
<?php else : ?>
<div class="<?= $_p ?>field mb-2">
    <label class="<?= $_p ?>label" for="password"><?= Html::encode(Module::t('Password')) ?></label>
    <?= Html::passwordInput('password', '', [
        'id' => 'password',
        'class' => $_p . 'input',
        'autocomplete' => 'current-password',
        'required' => true,
    ]) ?>
    <?php if ($provider !== null) : ?>
        <div class="form-text small">
            <?= Html::a(
                Html::encode(Module::t('No password? Confirm with {provider}', ['provider' => OAuthLink::label($provider)])),
                ['/auth/default/confirm-identity', 'provider' => $provider],
                ['class' => $_p . 'link']
            ) ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>
<?= Html::submitButton(Module::t('Send Verification Code'), [
    'class' => $_single
        ? 'btn bg-white border border-2 border-success text-dark fw-bold w-100 mb-2 auth-sms-submit'
        : 'btn btn-outline-success auth-btn mb-3',
    'disabled' => !$_canSend,
]) ?>
<?= Html::endForm() ?>

<p class="<?= $_footer ?> mb-1">
    <?= Html::a(Module::t('I already have a code'), ['/auth/default/verify-sms-verification'], ['class' => $_p . 'link']) ?>
</p>
<p class="<?= $_footer ?> mb-0">
    <?= Html::a(Module::t('Back to Profile'), ['/site/profile/edit'], ['class' => $_p . 'link']) ?>
</p>
<?php $_body = ob_get_clean(); ?>

<?php if ($_single) : ?>
<div class="position-fixed top-0 start-0 vw-100 vh-100 d-flex flex-column overflow-hidden bg-white auth-sms-overlay">
    <div class="d-flex flex-column flex-grow-1 align-items-center justify-content-center w-100 pt-5">
        <div class="d-flex flex-column align-items-center mb-4">
            <?= Html::img($iconBundle->baseUrl . '/favicon.ico', ['alt' => $_appTitle, 'class' => 'auth-sms-logo']) ?>
            <span class="fw-bold fs-4 text-dark mt-2"><?= $_appTitle ?></span>
        </div>
        <div class="bg-white rounded-4 shadow-lg px-4 py-4 auth-sms-card">
            <h3 class="card-title text-center mb-1 fw-bold text-dark"><?= Html::encode(Module::t('Verify Your Phone Number')) ?></h3>
            <p class="text-center text-muted mb-3">
                <?= Html::encode(Module::t('Enter the phone number you want to verify. We will send a 6-digit code by SMS.')) ?>
            </p>
            <?= $_body ?>
        </div>
    </div>
</div>
<?php else : ?>
<div class="auth-fullscreen-wrapper">
    <div class="auth-left-panel mesh-gradient">
        <div class="auth-brand">
            <?= Html::img($iconBundle->baseUrl . '/favicon.ico', ['alt' => $_appTitle, 'class' => 'auth-logo-icon auth-brand-logo']) ?>
            <span class="auth-brand-name"><?= $_appTitle ?></span>
        </div>
    </div>
    <div class="auth-right-panel">
        <div class="auth-form-inner">
            <div class="auth-mobile-logo">
                <?= Html::img($iconBundle->baseUrl . '/favicon.ico', ['alt' => $_appTitle, 'class' => 'auth-logo-icon']) ?>
                <span class="auth-mobile-logo-name"><?= $_appTitle ?></span>
            </div>
            <div class="auth-form-header">
                <h2 class="auth-form-title"><?= Html::encode(Module::t('Verify Your Phone Number')) ?></h2>
                <p class="auth-form-subtitle">
                    <?= Html::encode(Module::t('Enter the number you want to verify. We will send a 6-digit code by SMS.')) ?>
                </p>
            </div>
            <?= $_body ?>
        </div>
    </div>
</div>
<?php endif; ?>
