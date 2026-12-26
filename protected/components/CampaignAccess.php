<?php
/**
 * Which campaigns the logged-in user may work with.
 *
 * An administrator whose group is listed in pkg_group_user_group is limited to the
 * clients of the groups assigned to it; any other administrator sees every campaign.
 */
class CampaignAccess
{
    /** Users a limited administrator may see. Bind :idgA0 to the administrator's group. */
    const VISIBLE_USERS_SQL = 'SELECT id FROM pkg_user WHERE id_group IN (SELECT gug.id_group FROM pkg_group_user_group gug WHERE gug.id_group_user = :idgA0)';

    private static $limitedGroup = false;

    /**
     * Group of the logged-in administrator when it is limited to some client groups, null otherwise.
     * It is read from the database, not from the session flag the panel sets when it loads its menu.
     */
    public static function limitedAdminGroup()
    {
        if (self::$limitedGroup !== false) {
            return self::$limitedGroup;
        }

        $session = Yii::app()->session;
        $idGroup = (int) $session['id_group'];
        $limited = $session['user_type'] == 1 && $idGroup > 0 && (int) Yii::app()->db->createCommand(
            'SELECT COUNT(*) FROM pkg_group_user_group WHERE id_group_user = :g'
        )->bindValue(':g', $idGroup, PDO::PARAM_INT)->queryScalar() > 0;

        return self::$limitedGroup = $limited ? $idGroup : null;
    }

    /** Condition that keeps only the users of the groups the limited administrator may see. */
    public static function groupCondition($groupColumn)
    {
        return $groupColumn . ' IN (SELECT gug.id_group FROM pkg_group_user_group gug WHERE gug.id_group_user = :idgA0)';
    }

    /** Condition that keeps only the rows whose owner column is a user the limited administrator may see. */
    public static function ownerCondition($ownerColumn)
    {
        return $ownerColumn . ' IN (' . self::VISIBLE_USERS_SQL . ')';
    }

    /** Condition that keeps only the rows whose campaign column is a campaign the limited administrator may see. */
    public static function campaignCondition($campaignColumn)
    {
        return $campaignColumn . ' IN (SELECT ca.id FROM pkg_campaign ca WHERE ' . self::ownerCondition('ca.id_user') . ')';
    }

    /** Whether the logged-in user may read or change this campaign. A campaign that does not exist is never accessible. */
    public static function canAccessCampaign($idCampaign)
    {
        return self::canAccessOwner(Yii::app()->db->createCommand('SELECT id_user FROM pkg_campaign WHERE id = :id')
            ->bindValue(':id', (int) $idCampaign, PDO::PARAM_INT)->queryScalar());
    }

    /** Whether the logged-in user may work with this contact of a phonebook. */
    public static function canAccessPhoneNumber($idPhoneNumber)
    {
        return self::canAccessOwner(Yii::app()->db->createCommand(
            'SELECT pb.id_user FROM pkg_phonenumber pn JOIN pkg_phonebook pb ON pb.id = pn.id_phonebook WHERE pn.id = :id'
        )->bindValue(':id', (int) $idPhoneNumber, PDO::PARAM_INT)->queryScalar());
    }

    /** Whether the logged-in user may work with what belongs to this user id (false or null: nothing found). */
    public static function canAccessOwner($owner)
    {
        if ($owner === false || $owner === null) {
            return false;
        }

        $db      = Yii::app()->db;
        $session = Yii::app()->session;
        if ($session['isAdmin']) {
            $group = self::limitedAdminGroup();
            if ($group === null) {
                return true;
            }

            return (int) $db->createCommand('SELECT COUNT(*) FROM pkg_user WHERE id = :owner AND ' . self::ownerCondition('id'))
                ->bindValue(':owner', (int) $owner, PDO::PARAM_INT)
                ->bindValue(':idgA0', $group, PDO::PARAM_INT)
                ->queryScalar() > 0;
        }

        if ($session['isAgent']) {
            return (int) $db->createCommand('SELECT COUNT(*) FROM pkg_user WHERE id = :owner AND id_user = :agent')
                ->bindValue(':owner', (int) $owner, PDO::PARAM_INT)
                ->bindValue(':agent', (int) $session['id_user'], PDO::PARAM_INT)
                ->queryScalar() > 0;
        }

        return $session['isClient'] && (int) $owner === (int) $session['id_user'];
    }
}
