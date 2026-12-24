<?php
/**
 * Base for the modules whose rows belong to a campaign and have no user column of their
 * own (Campaign Optimizer). The generic filter for limited administrators works on
 * t.id_user, so here the limit is applied through the campaign's owner instead.
 *
 * A limited administrator may read, save one record, delete records by id and call the
 * actions listed in $limitedAdminActions, always for campaigns of its own clients.
 * Exports and changes by filter are refused for it: those paths do not carry the limit.
 */
class CampaignScopedController extends Controller
{
    /** Extra actions a limited administrator may call. Each one must check the campaign with requireCampaignAccess(). */
    protected $limitedAdminActions = [];

    public function init()
    {
        parent::init();
        $this->guardLimitedAdmin();
    }

    public function applyFilterToLimitedAdmin()
    {
        $group = CampaignAccess::limitedAdminGroup();
        if ($group !== null) {
            $this->addTrustedFilter(CampaignAccess::campaignCondition('t.id_campaign'));
            $this->paramsFilter['idgA0'] = $group;
        }
    }

    /** Stops the request unless the logged-in user may work with this campaign. */
    protected function requireCampaignAccess($idCampaign)
    {
        if (! CampaignAccess::canAccessCampaign((int) $idCampaign)) {
            $this->refuse();
        }
    }

    private function refuse()
    {
        $message = Yii::t('zii', 'Campaign not found or access denied.');
        echo json_encode([
            $this->nameSuccess => false,
            $this->nameMsg     => $message,
            'message'          => $message,
            'errors'           => $message,
        ]);
        exit;
    }

    private function guardLimitedAdmin()
    {
        if (CampaignAccess::limitedAdminGroup() === null) {
            return;
        }

        $action  = strtolower((string) $this->actionName);
        $allowed = array_merge(['read', 'save', 'destroy'], array_map('strtolower', $this->limitedAdminActions));
        if (! in_array($action, $allowed, true)) {
            $this->refuse();
        }
        if ($action !== 'save' && $action !== 'destroy') {
            return;
        }

        if (isset($_POST['filter']) && strlen((string) $_POST['filter']) > 0) {
            $this->refuse();
        }

        $namePk = $this->abstractModel->primaryKey();
        $values = $this->getAttributesRequest();
        $rows   = (is_array($values) && array_key_exists(0, $values)) ? $values : [$values];
        foreach ($rows as $row) {
            $pk = is_array($row) && isset($row[$namePk]) ? $row[$namePk] : null;
            if (! is_array($row) || is_array($pk)) {
                $this->refuse();
            }

            $known = false;
            if ((int) $pk > 0) {
                $model = $this->abstractModel->findByPk((int) $pk);
                $this->requireCampaignAccess($model ? $model->id_campaign : 0);
                $known = true;
            }
            if (isset($row['id_campaign'])) {
                $this->requireCampaignAccess($row['id_campaign']);
                $known = true;
            }
            if (! $known) {
                $this->refuse();
            }
        }
    }
}
