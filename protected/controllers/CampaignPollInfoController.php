<?php
/**
 * Acoes do modulo "CampaignPollInfo".
 *
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author  Adilson Leffa Magnus.
 * @copyright   Todos os direitos reservados.
 * ###################################
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 * 28/10/2012
 */

class CampaignPollInfoController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = ['idCampaignPoll' => 'name'];

    public $nameFileReport = 'exported';

    public $fieldsFkReport = [
        'id_campaign_poll' => [
            'table'       => 'pkg_campaign_poll',
            'pk'          => 'id',
            'fieldReport' => 'name',
        ],
    ];

    public function init()
    {
        $this->instanceModel = new CampaignPollInfo;
        $this->abstractModel = CampaignPollInfo::model();
        $this->titleReport   = Yii::t('zii', 'Poll Info');
        parent::init();
    }

    /** An answer belongs to the owner of its poll. */
    protected function limitedAdminCondition()
    {
        return 't.id_campaign_poll IN (SELECT cp.id FROM pkg_campaign_poll cp WHERE ' . CampaignAccess::ownerCondition('cp.id_user') . ')';
    }

    public function extraFilterCustomClient($filter)
    {
        $this->join .= 'JOIN pkg_campaign_poll cp ON cp.id = id_campaign_poll';
        $filter .= ' AND cp.id_user = :clfby';
        $this->paramsFilter[':clfby'] = Yii::app()->session['id_user'];
        return $filter;
    }

    public function extraFilterCustomAgent($filter)
    {
        $this->join .= 'JOIN pkg_campaign_poll cp ON cp.id = id_campaign_poll';
        $this->join .= ' JOIN pkg_user user ON cp.id_user = user.id ';

        $filter .= ' AND user.id_user = :agfby';
        $this->paramsFilter[':agfby'] = Yii::app()->session['id_user'];

        return $filter;
    }

    public function subscribeColunms($columns = '')
    {

        for ($i = 0; $i < count($columns); $i++) {

            if ($columns[$i]['dataIndex'] == 'resposta') {
                $columns[$i]['header'] = 'DTMF';
            }

        }

        $columns[] = ['header' => 'Response', 'dataIndex' => 'resposta_text'];

        return $columns;
    }

}
