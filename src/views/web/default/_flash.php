<?php

use yii\helpers\Html;

/*
 * Flash messages inside the auth card. The full-screen auth layouts cover the layout's toast area, so the
 * messages are shown here and removed from the session. Every message is encoded: flashes are plain text.
 */
$_types = ['success' => 'success', 'info' => 'info', 'warning' => 'warning', 'error' => 'danger', 'danger' => 'danger'];
foreach ($_types as $_key => $_class) {
    foreach ((array) Yii::$app->session->getFlash($_key, [], true) as $_message) {
        if (is_string($_message) && $_message !== '') {
            echo Html::tag('div', Html::encode($_message), ['class' => 'alert alert-' . $_class . ' py-2 mb-2 small', 'role' => 'alert']);
        }
    }
}
