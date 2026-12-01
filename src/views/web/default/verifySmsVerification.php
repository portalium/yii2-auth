<?php

use yii\helpers\Html;
use portalium\auth\Module;
use portalium\auth\bundles\AuthAsset;
use portalium\theme\bundles\IconAsset;
use portalium\user\models\User;

/* @var $this yii\web\View */
/* @var $user portalium\user\models\User */
/* @var $pendingPhone string|null */

$this->title = Module::t('Enter Verification Code');

AuthAsset::register($this);
$iconBundle = IconAsset::register($this);

$_appTitle = Html::encode(Yii::$app->setting->getValue('app::title') ?? 'Portalium');

try {
    $_layout = Yii::$app->setting->getValue('auth::layout_style') ?? 'split';
} catch (\Exception $e) {
    $_layout = 'split';
}

$_alreadyVerified = (int) $user->sms_verified === User::SMS_VERIFY && (string) $user->tel_no !== '';
$_single = $_layout === 'single';
$_p = $_single ? 'auth-sl-' : 'auth-';
$_footer = $_single ? 'auth-sl-footer-text' : 'auth-footer';
$_subtitle = $pendingPhone
    ? Module::t('Enter the 6-digit code we sent to {phone}.', ['phone' => $pendingPhone])
    : Module::t('Enter the 6-digit code we sent to your phone.');
?>

<?php ob_start(); ?>
<?= $this->render('_flash') ?>
<?php if ($_alreadyVerified && !$pendingPhone) : ?>
    <div class="alert alert-info py-2 mb-2 small"><?= Html::encode(Module::t('Your phone number is already verified.')) ?></div>
<?php endif; ?>

<?= Html::beginForm(['/auth/default/verify-sms-verification'], 'post', ['id' => 'verify-sms-form']) ?>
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
<?= Html::submitButton(Module::t('Verify'), [
    'class' => $_single
        ? 'btn bg-white border border-2 border-success text-dark fw-bold w-100 mb-2 auth-sms-submit'
        : 'btn btn-outline-success auth-btn mb-3',
]) ?>
<?= Html::endForm() ?>

<p class="<?= $_footer ?> mb-0">
    <?= Html::encode(Module::t('Need a new code?')) ?>
    <?= Html::a(Module::t('Request again'), ['/auth/default/request-sms-verification'], ['class' => $_p . 'link']) ?>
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
            <h3 class="card-title text-center mb-1 fw-bold text-dark"><?= Html::encode(Module::t('Enter Verification Code')) ?></h3>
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
                <h2 class="auth-form-title"><?= Html::encode(Module::t('Enter Verification Code')) ?></h2>
                <p class="auth-form-subtitle"><?= Html::encode($_subtitle) ?></p>
            </div>
            <?= $_body ?>
        </div>
    </div>
</div>
<?php endif; ?>
