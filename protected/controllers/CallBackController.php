<?php
/**
 * Acoes do modulo "CallBack".
 *
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v2.1
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 * 19/09/2012
 */

class CallBackController extends Controller
{
    public $attributeOrder        = 't.id DESC';
    public $extraValues           = ['idUser' => 'username', 'idDid' => 'did'];
    public $fieldsInvisibleClient = [
        'variable',
    ];

    public function init()
    {
        $this->instanceModel = new CallBack;
        $this->abstractModel = CallBack::model();
        $this->titleReport   = Yii::t('zii', 'CallBack');
        parent::init();
    }

    public function actionReprocesar($value = '')
    {
        # recebe os parametros para o filtro
        $filter = $_POST['filter'];

        $this->filter = $filter ? $this->createCondition(json_decode($filter)) : '1';
        // Each role relaunches only what it may list: a client its own callbacks, a reseller those of its
        // clients, an administrator limited to some groups those of its groups.
        $this->filter = $this->extraFilter($this->filter);
        $this->applyFilterToLimitedAdmin();
        // A reseller's limit is a condition on the owner's account: it becomes a join.
        $this->join = '';
        $this->convertRelationFilter();
        SqlInject::sanitize($this->join);
        SqlInject::sanitize($this->filter);

        // The filter names its columns with the alias t, which updateAll() does not give the table.
        $command = Yii::app()->db->createCommand(
            'UPDATE pkg_callback t ' . $this->join . ' SET t.status = :relaunchStatus, t.num_attempt = 0, t.sessiontime = 0 WHERE ' . $this->filter
        );
        $command->bindValue(':relaunchStatus', '1', PDO::PARAM_STR);
        foreach ((array) $this->paramsFilter as $name => $value) {
            $command->bindValue(':' . ltrim($name, ':'), $value, PDO::PARAM_STR);
        }
        $command->execute();
        echo json_encode([
            'success' => true,
            'msg'     => $this->msgSuccess,
        ]);
    }
}
