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
    /**
     * Sessions, session limit, sign-up source, OAuth codes and SMS verification codes describe the person, so they
     * are deleted for both actions. A sign-in provider (SSO) belongs to its workspace: on transfer it goes to the chosen user; on delete it
     * goes with a workspace the user owns (the workspace module deletes that one) and otherwise stays without an owner.
     * auth_oauth_identity goes through its foreign key (CASCADE); auth_log is kept as the audit trail and is purged by
     * auth::log_retention_days.
     */
    public function onUserDeleteBefore($event)
    {
        [$idUser, $action, $defaultUser] = UserDataHandler::payload($event);

        $this->deletePersonalRows($idUser);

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

    /**
     * In-app account deletion (the account row is kept): nothing may sign in to it again, so the linked Google/Apple
     * identities are deleted too; with a real delete they go through their foreign key. A sign-in provider the user
     * set up keeps pointing at the row, like the rest of the workspace's records.
     */
    public function onUserAnonymizeBefore($event)
    {
        $idUser = (int) $event->payload['id'];

        $this->deletePersonalRows($idUser);
        UserDataHandler::applyTable(UserDataHandler::ACTION_DELETE, '{{%' . Module::$tablePrefix . 'oauth_identity}}', $idUser, null);
    }

    private function deletePersonalRows(int $idUser): void
    {
        $tables = [
            AuthSession::tableName(),
            '{{%' . Module::$tablePrefix . 'session_limit}}',
            SignupSource::table(),
            '{{%' . OAuthLegacyLink::table() . '}}',
            '{{%' . Module::$tablePrefix . 'oauth_code}}',
            '{{%' . Module::$tablePrefix . 'sms_verification}}',
        ];
        foreach ($tables as $table) {
            UserDataHandler::applyTable(UserDataHandler::ACTION_DELETE, $table, $idUser, null);
        }
    }
}
