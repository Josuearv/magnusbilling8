<?php

/**
 * Override default Controller methods.
 *
 * MagnusBilling <info@magnusbilling.com>
 * 11/05/2017
 */
class Controller extends BaseController
{
    public $nofilterPerAdminGroup = [
        'offer',
        'module',
        'methodpay',
        'groupUserGroup',
        'groupUser',
        'campaignRestrictPhone',
        'plan',
        'prefix',
        'provider',
        'rate',
        'refillprovider',
        'servers',
        'services',
        'smtps',
        'templateMail',
        'trunk',
        'trunkReport',
        'userType',
        'groupuser',
        'configuration',
        'invoices',
        'statusSystem',
        'firewall',
        // The other Campaign Optimizer modules limit by campaign owner: see CampaignScopedController.
        'campaignoptimizerlog',
    ];

    // Modules an administrator limited to some groups may read but not change: they define its limit.
    public $readOnlyForLimitedAdmin = [
        'groupUser',
        'groupUserGroup',
        'groupModule',
    ];

    //Allowed controllers to no admin users use updateall
    public $controllerAllowUpdateAll = [
        'rateCallshop',
    ];

    public function authorizedNoSession($value = false)
    {

        $allow = [
            'site',
            'authentication',
            'overrides/authenticationOR',
            'asteriskDialplan',
            'asteriskFiles',
            'signup',
            'call0800Web',
            'ata',
            'buyCredit',
            'callApp',
            'clicToCall',
            'efi',
            'joomla',
            'mBillingSoftphone',
            'pagSeguro',
            'paypal',
            'placetoPay',
            'pagHiper',
            'mercadoPago',
            'molPay',
            'sms',
        ];

        if ($value) {

            $allow[] = $value;
        }
        return in_array($this->controllerName, $allow);
    }
}
