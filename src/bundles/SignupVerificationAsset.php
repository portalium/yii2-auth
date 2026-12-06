<?php

namespace portalium\auth\bundles;

use yii\web\AssetBundle;

class SignupVerificationAsset extends AssetBundle
{
    public $sourcePath = '@vendor/portalium/yii2-auth/src/assets/signup-verification';

    public $js = [
        'js/resend-countdown.js',
    ];

    public $depends = [
        AuthAsset::class,
    ];

    public $publishOptions = [
        'forceCopy' => YII_DEBUG,
    ];
}
