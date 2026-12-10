<?php

namespace app\components\association;

use Yii;
use app\components\Log;
use app\models\Members;
use app\models\MembershipPayments;
use app\models\Merchants;
use app\models\Users;
use yii\db\IntegrityException;
use yii\db\Query;

final class MemberDeletion
{
    public static function canDelete(Members $member, int $actorId): bool
    {
        return $member->profile !== null && self::unlinked($member, $actorId);
    }

    /**
     * SIP-048: account mai confermato (in attesa della mail di attivazione), eliminabile da Users anche se non compare
     * nell'elenco dei soci. Stesse regole del socio: profilo User, nessun pagamento, merchant o POS, non sé stessi.
     */
    public static function canDeletePending(Users $user, int $actorId): bool
    {
        return $user->canRequestActivation() && self::unlinked($user, $actorId);
    }

    /** Elimina un account mai confermato (Users); false se nel frattempo non è più eliminabile. */
    public static function deletePending(int $id, int $actorId): bool
    {
        return self::deleteIf($id, static fn() => ($user = Users::findOne($id)) !== null && self::canDeletePending($user, $actorId),
            'Unconfirmed account deleted: user %d');
    }

    private static function unlinked(Users $user, int $actorId): bool
    {
        $id = (int) $user->id;
        return $id !== $actorId
            && (int) ($user->privilege->level ?? -1) === 0 && (int) $user->is_merchant === 0
            && !MembershipPayments::find()->where(['user_id' => $id])->exists()
            && !Merchants::find()->where(['user_id' => $id])->exists()
            && !(new Query())->from('{{%pos_operators}}')->where(['user_id' => $id])->exists()
            && !(new Query())->from('{{%pos_operator_sessions}}')->where(['user_id' => $id])->exists();
    }

    public static function delete(int $id, int $actorId): bool
    {
        return self::deleteIf($id, static fn() => ($member = Members::findOne($id)) !== null && self::canDelete($member, $actorId),
            'Member and account deleted: user %d');
    }

    private static function deleteIf(int $id, callable $allowed, string $logFormat): bool
    {
        $db = Yii::$app->db;
        try {
            return $db->transaction(static function () use ($db, $id, $allowed, $logFormat): bool {
                // The parent lock serializes status updates and new FK-backed dependents.
                if ($db->createCommand('SELECT id FROM {{%users}} WHERE id=:id FOR UPDATE', [':id' => $id])->queryScalar() === false) {
                    return false;
                }
                if (!$allowed()) {
                    return false;
                }
                // Delete the account once; owned member profile and consents cascade.
                if ($db->createCommand()->delete('{{%users}}', ['id' => $id])->execute() !== 1) {
                    return false;
                }
                Log::event(sprintf($logFormat, $id), Log::TYPE_DATA);
                return true;
            });
        } catch (IntegrityException $error) {
            return false;
        }
    }
}
