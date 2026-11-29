<?php

namespace portalium\auth\components;

use portalium\auth\models\AuthProvider;
use portalium\auth\models\AuthSession;
use portalium\auth\Module;
use portalium\user\components\UserDataHandler;
use portalium\user\components\UserDeleteException;
use portalium\workspace\models\Workspace;
use Yii;
use yii\base\BaseObject;

class TriggerActions extends BaseObject
{
    public function init()
    {
        parent::init();
    }

    /**
     * Sessions, session limit, sign-up source and OAuth codes describe the person, so they are deleted for both
     * actions. A sign-in provider (SSO) belongs to its workspace: on transfer it goes to the chosen user; on delete it
     * goes with a workspace the user owns (the workspace module deletes that one) and otherwise stays without an owner.
     * auth_oauth_identity goes through its foreign key (CASCADE); auth_log is kept as the audit trail and is purged by
     * auth::log_retention_days.
     */
    public function onUserDeleteBefore($event)
    {
        [$idUser, $action, $defaultUser] = UserDataHandler::payload($event);

        foreach ([
            AuthSession::tableName(),
            '{{%' . Module::$tablePrefix . 'session_limit}}',
            SignupSource::table(),
            '{{%' . Module::$tablePrefix . 'oauth_code}}',
        ] as $table) {
            UserDataHandler::applyTable(UserDataHandler::ACTION_DELETE, $table, $idUser, null);
        }

        if (Yii::$app->db->getTableSchema(AuthProvider::tableName(), true) === null) {
            return;
        }
        if ($action === UserDataHandler::ACTION_TRANSFER) {
            UserDataHandler::transfer(AuthProvider::class, $idUser, $defaultUser);
            return;
        }

        $ownWorkspaces = Workspace::find()->select('id_workspace')->where(['id_user' => $idUser]);
        foreach (AuthProvider::find()->where(['id_user' => $idUser, 'id_workspace' => $ownWorkspaces])->all() as $provider) {
            if ($provider->delete() === false) {
                throw new UserDeleteException(Module::t('Could not delete {name}.', ['name' => $provider->name]));
            }
        }
        AuthProvider::updateAll(['id_user' => null], ['id_user' => $idUser]);
    }
}
