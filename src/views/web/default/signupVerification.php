<?php

use yii\helpers\Html;
use portalium\auth\Module;
use portalium\auth\bundles\SignupVerificationAsset;
use portalium\auth\components\SignupVerificationService;
use portalium\auth\controllers\web\DefaultController;
use portalium\theme\bundles\IconAsset;

/* @var $this yii\web\View */
/* @var $method string SignupVerificationService::METHOD_EMAIL | METHOD_SMS */
/* @var $codeSent bool */
/* @var $destination string masked address or number the code went to */
/* @var $maskedEmail string */
/* @var $telNo string */
/* @var $step int */
/* @var $steps int */
/* @var $smsAvailable bool */
/* @var $resendIn int seconds until another code may be requested */

$this->title = Module::t('Verify Your Account');

SignupVerificationAsset::register($this);
$iconBundle = IconAsset::register($this);

$_appTitle = Html::encode(Yii::$app->setting->getValue('app::title') ?? 'Portalium');

try {
    $_layout = Yii::$app->setting->getValue('auth::layout_style') ?? 'split';
} catch (\Exception $e) {
    $_layout = 'split';
}

$_isSms = $method === SignupVerificationService::METHOD_SMS;
$_single = $_layout === 'single';
$_p = $_single ? 'auth-sl-' : 'auth-';
$_footer = $_single ? 'auth-sl-footer-text' : 'auth-footer';
$_submitClass = $_single
    ? 'btn bg-white border border-2 border-success text-dark fw-bold w-100 mb-2 auth-sms-submit'
    : 'btn btn-outline-success auth-btn mb-3';
if ($codeSent) {
    $_subtitle = Module::t('Enter the 6-digit code we sent to {destination}.', ['destination' => $destination]);
} elseif ($_isSms) {
    $_subtitle = Module::t('Enter your phone number. We will send a 6-digit code by SMS.');
} else {
    $_subtitle = Module::t('We will send a 6-digit code to {email}.', ['email' => $maskedEmail]);
}
$_action = ['/auth/default/signup-verification'];
$_prefix = DefaultController::SIGNUP_PHONE_PREFIX;
$_national = strpos($telNo, $_prefix) === 0 ? substr($telNo, strlen($_prefix)) : '';
?>

<?php ob_start(); ?>
<?= $this->render('_flash') ?>
<?php if ($steps > 1) : ?>
    <p class="small text-muted mb-2"><?= Html::encode(Module::t('Step {step} of {steps}', ['step' => $step, 'steps' => $steps])) ?></p>
<?php endif; ?>
<?php if ($_isSms && !$smsAvailable) : ?>
    <div class="alert alert-warning py-2 mb-2 small"><?= Html::encode(Module::t('SMS verification is not available.')) ?></div>
<?php endif; ?>

<?php if ($codeSent) : ?>
    <?= Html::beginForm($_action, 'post', ['id' => 'signup-verification-code-form']) ?>
    <?= Html::hiddenInput('step', 'verify') ?>
    <div class="<?= $_p ?>field mb-2">
        <label class="<?= $_p ?>label" for="code"><?= Html::encode(Module::t('Verification Code')) ?></label>
        <?= Html::textInput('code', '', [
            'id' => 'code',
            'class' => $_p . 'input',
            'placeholder' => '000000',
            'inputmode' => 'numeric',
            'pattern' => '\d{6}',
            'maxlength' => 6,
            'autocomplete' => 'one-time-code',
            'autofocus' => true,
            'required' => true,
        ]) ?>
    </div>
    <?= Html::submitButton(Module::t('Verify'), ['class' => $_submitClass]) ?>
    <?= Html::endForm() ?>

    <div class="<?= $_footer ?> mb-0">
        <?= Html::encode(Module::t('Need a new code?')) ?>
        <?= Html::beginForm($_action, 'post', ['id' => 'signup-verification-resend-form', 'class' => 'd-inline']) ?>
        <?= Html::hiddenInput('step', 'send') ?>
        <?php if ($_isSms) : ?>
            <?= Html::hiddenInput('tel_no', $_national) ?>
        <?php endif; ?>
        <?= Html::submitButton(Module::t('Send a new code'), [
            'class' => 'auth-link-button',
            'data-resend-in' => $resendIn,
        ]) ?>
        <?= Html::endForm() ?>
        <?php if ($_isSms) : ?>
            ·
            <?= Html::beginForm($_action, 'post', ['id' => 'signup-verification-change-number-form', 'class' => 'd-inline']) ?>
            <?= Html::hiddenInput('step', 'change-number') ?>
            <?= Html::submitButton(Module::t('Use another number'), ['class' => 'auth-link-button']) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </div>
<?php else : ?>
    <?= Html::beginForm($_action, 'post', ['id' => 'signup-verification-send-form']) ?>
    <?= Html::hiddenInput('step', 'send') ?>
    <?php if ($_isSms) : ?>
        <div class="<?= $_p ?>field mb-2">
            <label class="<?= $_p ?>label" for="tel_no"><?= Html::encode(Module::t('Phone Number')) ?></label>
            <div class="input-group">
                <span class="input-group-text"><?= Html::encode($_prefix) ?></span>
                <?= Html::input('tel', 'tel_no', $_national, [
                    'id' => 'tel_no',
                    'class' => 'form-control ' . $_p . 'input',
                    'placeholder' => '5551234567',
                    'inputmode' => 'numeric',
                    'autocomplete' => 'tel-national',
                    'maxlength' => 14,
                    'required' => true,
                ]) ?>
            </div>
            <div class="form-text small text-muted auth-sms-hint"><?= Html::encode(Module::t('Enter the number without the leading 0, e.g. 5551234567')) ?></div>
        </div>
    <?php endif; ?>
    <?= Html::submitButton(Module::t('Send Code'), [
        'class' => $_submitClass,
        'disabled' => $_isSms && !$smsAvailable,
    ]) ?>
    <?= Html::endForm() ?>
<?php endif; ?>
<?php $_body = ob_get_clean(); ?>

<?php if ($_single) : ?>
<div class="position-fixed top-0 start-0 vw-100 vh-100 d-flex flex-column overflow-hidden bg-white auth-sms-overlay">
    <div class="d-flex flex-column flex-grow-1 align-items-center justify-content-center w-100 pt-5">
        <div class="d-flex flex-column align-items-center mb-4">
            <?= Html::img($iconBundle->baseUrl . '/favicon.ico', ['alt' => $_appTitle, 'class' => 'auth-sms-logo']) ?>
            <span class="fw-bold fs-4 text-dark mt-2"><?= $_appTitle ?></span>
        </div>
        <div class="bg-white rounded-4 shadow-lg px-4 py-4 auth-sms-card">
            <h3 class="card-title text-center mb-1 fw-bold text-dark"><?= Html::encode(Module::t('Verify Your Account')) ?></h3>
            <p class="text-center text-muted mb-3"><?= Html::encode($_subtitle) ?></p>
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
                <h2 class="auth-form-title"><?= Html::encode(Module::t('Verify Your Account')) ?></h2>
                <p class="auth-form-subtitle"><?= Html::encode($_subtitle) ?></p>
            </div>
            <?= $_body ?>
        </div>
    </div>
</div>
<?php endif; ?>
