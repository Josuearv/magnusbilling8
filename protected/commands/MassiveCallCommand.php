<?php

/**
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
 *
 */
class MassiveCallCommand extends ConsoleCommand
{
    public function run($args)
    {
        try {
            return $this->dispatch($args);
        } finally {
            // Each campaign runs in its own timezone; leave the process as it was.
            LoadConfig::pinTimezone(null);
        }
    }

    /** Seconds after which a pass leaves no room before the next minute starts. */
    const SLOW_PASS_SECONDS = 50;

    /** Totals of the pass, for its summary line. */
    private $passStats = ['campaigns' => 0, 'calls' => 0, 'noTrunk' => 0];

    /**
     * Cron starts a pass every minute. When the previous process is still alive the base class
     * stops this one before run(): the calls of this minute are not sent, so it is written down.
     */
    protected function onAlreadyRunning()
    {
        Yii::log('MassiveCall: minute skipped, the previous pass is still running.', CLogger::LEVEL_ERROR, 'massivecall');
        Yii::getLogger()->flush(true);
    }

    public static function isSlowPass($seconds)
    {
        return $seconds >= self::SLOW_PASS_SECONDS;
    }

    /**
     * Second, counted from the start of a campaign's batch, at which its call number $position
     * (0 = first) leaves at $frequency calls per minute: the first at +1 s and the rest spread
     * evenly over the following minute.
     */
    public static function callDelay($position, $frequency)
    {
        return 1 + (int) floor($position * 60 / max(1, (int) $frequency));
    }

    private function dispatch($args)
    {
        $startedAt    = microtime(true);
        $scheduledRun = ! (isset($args[0]) && (int) $args[0] > 0);

        $lockPath = sys_get_temp_dir() . '/magnusbilling-campaign-dispatch.lock';
        $lock     = @fopen($lockPath, 'c');
        if ($lock !== false) {
            @chmod($lockPath, 0666);
        }
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            echo Yii::t('zii', 'Another campaign dispatch is already in progress. Wait a moment and try again.') . "\n";
            if ($scheduledRun) {
                // The calls of this minute are not sent: another dispatch (a manual one from the panel) holds the lock.
                Yii::log('MassiveCall: minute skipped, another campaign dispatch is in progress.', CLogger::LEVEL_ERROR, 'massivecall');
            }
            return 1;
        }

        try {
            return $this->dispatchCampaigns($args);
        } finally {
            $seconds = microtime(true) - $startedAt;
            if ($scheduledRun) {
                $summary = sprintf('MassiveCall: %d campaign(s), %d call(s) queued in %.1f s', $this->passStats['campaigns'], $this->passStats['calls'], $seconds);
                if ($this->passStats['noTrunk'] > 0) {
                    $summary .= sprintf(', %d without an active trunk', $this->passStats['noTrunk']);
                }
                echo $summary . "\n";
                if (self::isSlowPass($seconds)) {
                    Yii::log($summary . '. The pass is close to one minute: the next one may be skipped.', CLogger::LEVEL_ERROR, 'massivecall');
                }
            }
        }
    }

    private function dispatchCampaigns($args)
    {

        $magnusDir = '/usr/local/src/magnus';
        $soundsDir = '/usr/local/src/magnus/sounds';
        if (is_dir($magnusDir)) {
            @chmod($magnusDir, 0755);
        }
        if (! is_dir($soundsDir)) {
            @mkdir($soundsDir, 0777, true);
        }
        if (is_dir($soundsDir)) {
            @chmod($soundsDir, 0777);
            foreach (glob($soundsDir . '/idCampaign_*') ?: [] as $soundFile) {
                @chmod($soundFile, 0666);
            }
        }
        $agiDir = '/var/www/html/mbilling/resources/asterisk';
        if (is_dir($agiDir)) {
            @chmod($agiDir, 0755);
            foreach (glob($agiDir . '/*.php') ?: [] as $agiPhp) {
                @chmod($agiPhp, basename($agiPhp) === 'mbilling.php' ? 0755 : 0644);
            }
        }

        $config         = LoadConfig::getConfig();
        $UNIX_TIMESTAMP = "UNIX_TIMESTAMP(";
        $idCampaign     = isset($args[0]) ? (int) $args[0] : 0;
        if ($idCampaign > 0) {
            $this->debug = 1;
        }

        // Cada campaña se evalúa en la zona horaria de su propia configuración del optimizador.
        // Las que no tienen configuración, o la tienen en OBSERVATION, usan la zona horaria del
        // sistema: en OBSERVATION el optimizador no cambia cuándo marca la campaña.
        $campaignTimezones = [];
        if (class_exists('CampaignOptimizerConfig')) {
            foreach (CampaignOptimizerConfig::model()->findAll('activated = 1') as $optTzModel) {
                if (! empty($optTzModel->timezone) && in_array($optTzModel->mode, ['ACTIVE', 'ENFORCING'], true)) {
                    $campaignTimezones[(int) $optTzModel->id_campaign] = $optTzModel->timezone;
                }
            }
        }

        $tab_day = [1 => 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

        $candidateSql = 'SELECT id FROM pkg_campaign WHERE status = 1 AND type = 1 AND frequency > 0';
        if ($idCampaign > 0) {
            $candidateSql .= ' AND id = :id_campaign';
        }
        $candidateSql    .= ' ORDER BY RAND()';
        $candidateCommand = Yii::app()->db->createCommand($candidateSql);
        if ($idCampaign > 0) {
            $candidateCommand->bindValue(':id_campaign', $idCampaign, PDO::PARAM_INT);
        }

        $modelCampaign = [];
        foreach ($candidateCommand->queryColumn() as $candidateId) {
            LoadConfig::pinTimezone($campaignTimezones[(int) $candidateId] ?? null);
            $name_day = $tab_day[date('N')];

            $candidate = Campaign::model()->find([
                'condition' => 'id = :id_campaign AND status = :key AND type = :key  AND ' . $name_day . ' = :key AND startingdate <= :key1 AND expirationdate > :key1
                        AND  daily_start_time <= :key2 AND daily_stop_time > :key2 AND frequency > 0',
                'params'    => [
                    ':id_campaign' => (int) $candidateId,
                    ':key'         => 1,
                    ':key1'        => date('Y-m-d H:i:s'),
                    ':key2'        => date('H:i:s'),
                ],
            ]);
            if ($candidate) {
                $modelCampaign[] = $candidate;
            }
        }

        if ($idCampaign > 0) {
            LoadConfig::pinTimezone($campaignTimezones[$idCampaign] ?? null);
        }
        $name_day = $tab_day[date('N')];

        if ($idCampaign > 0 && ! isset($modelCampaign[0])) {
            $campaign = Campaign::model()->findByPk($idCampaign);
            $reasons  = [];

            if (! isset($campaign->id)) {
                $reasons[] = Yii::t('zii', 'The selected campaign no longer exists. Refresh the list and select another campaign.');
            } else {
                if ((int) $campaign->status !== 1) {
                    $reasons[] = Yii::t('zii', 'Activate the campaign in the Status field.');
                }
                if ((int) $campaign->type !== 1) {
                    $reasons[] = Yii::t('zii', 'Change the campaign Type to Voice.');
                }
                if ((int) $campaign->frequency <= 0) {
                    $reasons[] = Yii::t('zii', 'Set the campaign Frequency to a value greater than zero.');
                }
                if ((int) $campaign->{$name_day} !== 1) {
                    $reasons[] = Yii::t(
                        'zii',
                        'Enable {day} in the campaign schedule.',
                        ['{day}' => Yii::t('zii', ucfirst($name_day))]
                    );
                }
                if ($campaign->startingdate > date('Y-m-d H:i:s')) {
                    $reasons[] = Yii::t(
                        'zii',
                        'The campaign starts on {date}. Wait until this date or change the Start date.',
                        ['{date}' => $campaign->startingdate]
                    );
                }
                if ($campaign->expirationdate <= date('Y-m-d H:i:s')) {
                    $reasons[] = Yii::t(
                        'zii',
                        'The campaign expired on {date}. Change the Expiration date.',
                        ['{date}' => $campaign->expirationdate]
                    );
                }
                if ($campaign->daily_start_time > date('H:i:s')) {
                    $reasons[] = Yii::t(
                        'zii',
                        'Calling starts at {time}. Wait until this time or change the Daily start time.',
                        ['{time}' => $campaign->daily_start_time]
                    );
                }
                if ($campaign->daily_stop_time <= date('H:i:s')) {
                    $reasons[] = Yii::t(
                        'zii',
                        'Calling ended at {time}. Change the Daily stop time to a later time.',
                        ['{time}' => $campaign->daily_stop_time]
                    );
                }
            }

            echo implode("\n", $reasons) . "\n";
            return 1;
        }

        if ($this->debug >= 1) {
            echo "\nFound " . count($modelCampaign) . " Campaign\n\n";
        }

        foreach ($modelCampaign as $campaign) {
            LoadConfig::pinTimezone($campaignTimezones[(int) $campaign->id] ?? null);

            if ($this->debug >= 1) {
                echo "SEARCH NUMBER IN CAMPAIGN " . $campaign->name . "\n";
            }
            $reportValues = '';

            $id_plan  = $campaign->id_plan > 0 ? $campaign->id_plan : $campaign->idUser->id_plan;
            $id_user  = $campaign->idUser->id;
            $username = $campaign->idUser->username;
            $id_agent = $campaign->idUser->id_user;

            if ($id_agent > 1) {
                $id_plan_agent = $id_plan;
                $modelAgent    = User::model()->findByPk((int) $id_agent);
                $id_plan       = $modelAgent->id_plan;
            } else {
                $id_plan_agent = 0;
            }

            if ((int) $campaign->type === 1) {
                $uploaddir = '/usr/local/src/magnus/sounds/';
                if (! file_exists($uploaddir)) {
                    $uploaddir = dirname(__FILE__) . '/../../sounds/';
                }
                if (class_exists('CampaignAudioService')) {
                    CampaignAudioService::rotateCampaignAudio((int) $campaign->id, $uploaddir);
                }
                $audioWav = $uploaddir . 'idCampaign_' . $campaign->id . '.wav';
                $audioGsm = $uploaddir . 'idCampaign_' . $campaign->id . '.gsm';
                $hasAudio = file_exists($audioWav) || file_exists($audioGsm);
                if (! $hasAudio && ! empty($campaign->audio)) {
                    $hasAudio = file_exists($uploaddir . $campaign->audio) || file_exists($campaign->audio);
                }
                if (! $hasAudio) {
                    if ($idCampaign > 0) {
                        echo Yii::t('zii', 'No audio file found for campaign "{campaign}". Upload a WAV or GSM audio file in the General tab.', ['{campaign}' => $campaign->name]) . "\n";
                        return 1;
                    }
                    if ($this->debug >= 1) {
                        echo "NO AUDIO FILE FOR CAMPAIGN " . $campaign->name . "\n\n\n";
                    }
                    continue;
                }
            }

            // Loaded once per campaign instead of once per number.
            $optConfig = class_exists('CampaignOptimizerConfig')
                ? (CampaignOptimizerConfig::model()->find('id_campaign = :c AND activated = 1', [':c' => (int) $campaign->id]) ?: false)
                : false;
            $optEnforced    = $optConfig && in_array($optConfig->mode, ['ACTIVE', 'ENFORCING'], true);
            $audioVersionId = null;
            try {
                $audioVersionId = class_exists('CampaignAudioService') ? CampaignAudioService::getActiveAudioVersionId((int) $campaign->id) : null;
            } catch (Exception $e) {
                // The attempts are recorded without their audio version; the calls still go out.
            }
            $attemptContext = ['config' => $optConfig, 'campaign' => $campaign];

            if (UserCreditManager::checkGlobalCredit($id_user) === false) {
                if ($idCampaign > 0) {
                    echo Yii::t('zii', 'User "{username}" has insufficient credit to make calls.', ['{username}' => $username]) . "\n";
                    return 1;
                }
                if ($this->debug >= 1) {
                    echo " USER NO CREDIT FOR CALL " . $username . "\n\n\n";
                }

                continue;
            }

            $modelServers = Servers::model()->count('status = 1 AND weight > 0 AND (type = :key OR type = :key1)', [':key' => 'mbilling', ':key1' => 'asterisk']);

            $campaign->frequency = $modelServers > 0 ? ceil($campaign->frequency / $modelServers) : $campaign->frequency;

            //get all campaign phonebook
            $modelCampaignPhonebook = CampaignPhonebook::model()->findAll(
                [
                    'condition' => 'id_campaign = :key',
                    'params'    => [':key' => $campaign->id],
                    'order'     => 'RAND()',
                ]
            );

            $ids_phone_books = [];
            foreach ($modelCampaignPhonebook as $key => $phonebook) {
                $ids_phone_books[] = $phonebook->id_phonebook;
            }

            if (empty($ids_phone_books)) {
                if ($idCampaign > 0) {
                    echo Yii::t('zii', 'Campaign "{campaign}" has no phonebooks assigned. Select one or more phonebooks in the General tab.', ['{campaign}' => $campaign->name]) . "\n";
                    return 1;
                }
                if ($this->debug >= 1) {
                    echo "NO PHONEBOOK ASSIGNED FOR CAMPAIGN " . $campaign->name . "\n\n\n";
                }
                continue;
            }

            $activePhonebooks = PhoneBook::model()->countByAttributes(['id' => $ids_phone_books, 'status' => 1]);
            if ($activePhonebooks == 0) {
                if ($idCampaign > 0) {
                    echo Yii::t('zii', 'The assigned phonebook(s) are inactive. Activate them in Phone Books.') . "\n";
                    return 1;
                }
                if ($this->debug >= 1) {
                    echo "ASSIGNED PHONEBOOKS ARE INACTIVE\n\n\n";
                }
                continue;
            }

            $criteria = new CDbCriteria();
            $criteria->addInCondition('id_phonebook', $ids_phone_books);
            $criteria->addCondition('status = :key AND creationdate < :key1');
            $criteria->params[':key']  = 1;
            $criteria->params[':key1'] = date('Y-m-d H:i:s');
            $criteria->limit           = $campaign->frequency;
            // Phonebook by phonebook, the oldest numbers first: the order of the ix_dial index.
            $criteria->order           = 'id_phonebook ASC, creationdate ASC, id ASC';
            $modelPhoneNumber          = PhoneNumber::model()->findAll($criteria);

            if ($this->debug >= 1) {
                echo 'Found ' . count($modelPhoneNumber) . ' Numbers in Campaign ' . "\n";
            }

            if (! isset($modelPhoneNumber[0])) {
                if ($idCampaign > 0) {
                    $totalNumbers = PhoneNumber::model()->countByAttributes(['id_phonebook' => $ids_phone_books]);
                    if ($totalNumbers == 0) {
                        echo Yii::t('zii', 'The assigned phonebook has no phone numbers.') . "\n";
                    } else {
                        $activeCount = PhoneNumber::model()->countByAttributes(['id_phonebook' => $ids_phone_books, 'status' => 1]);
                        if ($activeCount > 0) {
                            echo Yii::t('zii', 'There are active numbers, but their start time is in the future.') . "\n";
                        } else {
                            echo Yii::t('zii', 'All numbers in the phonebook have already been dialed or are inactive. Click "Reprocess" in Phone numbers or enable "Auto reprocess" in the campaign.') . "\n";
                        }
                    }
                    return 1;
                }
                if ($this->debug >= 1) {
                    echo "NO PHONE FOR CALL" . "\n\n\n";
                }

                continue;
            }

            $callsQueued    = 0;
            $noTrunk        = 0;
            $ids            = [];
            $batchStartedAt = time();

            foreach ($modelPhoneNumber as $phone) {
                $ids[] = $phone->id;
            }

            $criteria = new CDbCriteria();
            $criteria->addInCondition('id', $ids);
            PhoneNumber::model()->updateAll(
                [
                    'status' => '2',
                    'try'    => new CDbExpression('try + 1'),
                ],
                $criteria
            );

            foreach ($modelPhoneNumber as $phone) {

                $name_number = $phone->name;
                $destination = $phone->number;

                if ($campaign->restrict_phone == 1) {
                    $modelCampaignRestrictPhone = CampaignRestrictPhone::model()->find('number = :key', [':key' => $destination]);

                    if (isset($modelCampaignRestrictPhone->id)) {
                        $phone->status = 4;
                        $phone->save();
                        if ($this->debug >= 1) {
                            echo "NUMBER " . $destination . "WAS BLOCKED\n\n\n";
                        }

                        continue;
                    }
                }

                if ($phone->try > 1) {
                    $phone->status = 0;
                    $phone->save();
                    if ($this->debug >= 1) {
                        echo "DISABLE NUMBER  " . $destination . " AFTER TWO TRYING\n\n\n";
                    }

                    continue;
                }

                if (! strlen($destination)) {
                    $phone->status = 0;
                    $phone->save();
                    if ($this->debug >= 1) {
                        echo "DISABLE NUMBER  id =" . $phone->id . " NO DESTINATION \n\n\n";
                    }
                    continue;
                }

                $destination = Portabilidade::getDestination($destination, $id_plan);

                $searchTariff = Plan::model()->searchTariff($id_plan, $destination);

                if (! isset($searchTariff[1][0])) {
                    $phone->status = 0;
                    $phone->save();
                    if ($this->debug >= 1) {
                        echo " NO FOUND RATE TO CALL " . $username . "  DESTINATION $destination \n\n";
                    }

                    continue;
                }

                $searchTariff = $searchTariff[1];

                $routeParams = [':g' => (int) $searchTariff[0]['id_trunk_group']];
                if ($searchTariff[0]['trunk_group_type'] == 2) {
                    $sql = "SELECT * FROM pkg_trunk_group_trunk WHERE id_trunk_group = :g ORDER BY RAND()";
                } else if ($searchTariff[0]['trunk_group_type'] == 3) {
                    $sql = "SELECT *, (SELECT buyrate FROM pkg_rate_provider WHERE id_provider = tr.id_provider AND id_prefix = :p LIMIT 1) AS buyrate  FROM pkg_trunk_group_trunk t  JOIN pkg_trunk tr ON t.id_trunk = tr.id WHERE id_trunk_group = :g ORDER BY buyrate IS NULL , buyrate ";
                    $routeParams[':p'] = (int) $searchTariff[0]['id_prefix'];
                } else {
                    // Type 1 (in order), and any type the dialer has no rule of its own for, such as "Weight".
                    // Without this the query of the previous number was run again for this one.
                    $sql = "SELECT * FROM pkg_trunk_group_trunk WHERE id_trunk_group = :g ORDER BY id ASC";
                }
                $modelTrunkGroupTrunk = TrunkGroupTrunk::model()->findAllBySql($sql, $routeParams);

                // Each number uses the trunk of its own route. Without this the values of the
                // previous number stayed in place and the call left through that trunk.
                $idTrunk      = 0;
                $trunkcode    = '';
                $trunkprefix  = '';
                $removeprefix = '';
                $providertech = '';

                foreach ($modelTrunkGroupTrunk as $key => $trunk) {
                    $modelTrunk = Trunk::model()->findByPk((int) $trunk->id_trunk);
                    if (! $modelTrunk || $modelTrunk->status == 0) {
                        continue;
                    }
                    $idTrunk      = $modelTrunk->id;
                    $trunkcode    = $modelTrunk->trunkcode;
                    $trunkprefix  = $modelTrunk->trunkprefix;
                    $removeprefix = $modelTrunk->removeprefix;
                    $providertech = $modelTrunk->providertech;
                    break;
                }

                if ($idTrunk < 1) {
                    $noTrunk++;
                    if ($this->debug >= 1) {
                        echo "NO ACTIVE TRUNK TO CALL " . $destination . "\n\n";
                    }
                    continue;
                }

                if (substr($destination, 0, 4) == '1111') {
                    $destination = str_replace(substr($destination, 0, 7), '', $destination);
                }

                $extension = $destination;

                //retiro e adiciono os prefixos do tronco
                if (strncmp($destination, $removeprefix, strlen($removeprefix)) == 0 || substr(strtoupper($removeprefix), 0, 1) == 'X') {
                    $destination = substr($destination, strlen($removeprefix));
                }

                $destination = $trunkprefix . $destination;

                if (file_exists(dirname(__FILE__) . '/MassiveCallBeforeDial.php')) {
                    include dirname(__FILE__) . '/MassiveCallBeforeDial.php';
                }

                $dialstr = "$providertech/$destination@$trunkcode";

                $attempt = null;
                $attemptId = 0;
                $attemptUuid = "";
                if (class_exists("CampaignAttemptService")) {
                    try {
                        $attempt = CampaignAttemptService::reserveAttempt(
                            (int) $campaign->id,
                            (int) $phone->id,
                            (int) $id_user,
                            (string) $extension, // número marcado, sin el prefijo de la troncal
                            (int) $idTrunk,
                            $audioVersionId,
                            (string) $destination, // con prefijo de troncal: solo para restricciones guardadas así
                            $attemptContext
                        );
                        if ($attempt) {
                            $attemptId = (int) $attempt->id;
                            $attemptUuid = (string) $attempt->attempt_uuid;
                        } elseif ($optEnforced) {
                            if ($this->debug >= 1) {
                                echo "Skipping phone " . $destination . ": rejected by CampaignOptimizer policy (quota exhausted or suspended).\n";
                            }
                            // No hubo llamada: se deshace el intento contado al seleccionar el número.
                            // Sigue pendiente (2) y vuelve con el reproceso; devolverlo a activo haría
                            // que se eligiera en cada pasada y frenaría el auto-reproceso.
                            Yii::app()->db->createCommand(
                                'UPDATE pkg_phonenumber SET try = GREATEST(try - 1, 0) WHERE id = :id'
                            )->bindValue(':id', (int) $phone->id, PDO::PARAM_INT)->execute();
                            continue;
                        }
                    } catch (Exception $e) {
                        if ($this->debug >= 1) {
                            echo "CampaignAttemptService reservation error: " . $e->getMessage() . "\n";
                        }
                    }
                }

                $accountCode = $attemptId > 0
                    ? "MC!" . $campaign->id . "!" . $phone->id . "!" . $attemptId
                    : "MC!" . $campaign->name . "!" . $phone->id;

                $callVariables = [
                    'CALLED'           => $extension,
                    'USERNAME'         => $username,
                    'IDUSER'           => $id_user,
                    'PHONENUMBER_ID'   => $phone->id,
                    'PHONENUMBER_CITY' => (string) $phone->city,
                    'CAMPAIGN_ID'      => $campaign->id,
                    'RATE_ID'          => $searchTariff[0]['id_rate'],
                    'TRUNK_ID'         => $idTrunk,
                    'AGENT_ID'         => $id_agent,
                    'AGENT_ID_PLAN'    => $id_plan_agent,
                    'SIPDOMAIN'        => $config['global']['ip_servers'],
                ];
                if ($attemptId > 0) {
                    $callVariables['ATTEMPT_ID'] = (string) $attemptId;
                    $callVariables['ATTEMPT_UUID'] = (string) $attemptUuid;
                }

                $call = AsteriskAccess::buildCallFile([
                    'Channel'   => $dialstr,
                    'Callerid'  => $campaign->callerid,
                    'Account'   => $accountCode,
                    'Context'   => 'billing',
                    'Extension' => $extension,
                    'Priority'  => 1,
                ], $callVariables);

                if ($this->debug > 1) {
                    echo $call . "\n\n";
                }
                $reportValues .= '(' . $campaign->id . ', ' . $phone->id . ', ' . $id_user . ', ' . $idTrunk . ' , ' . time() . '),';

                // Calls are spread over the minute by the calls really queued, so a skipped number leaves no gap.
                // The slot is counted from the start of the batch: time spent preparing it is not added on top.
                $sleepNext = max(0, self::callDelay($callsQueued, $campaign->frequency) - (time() - $batchStartedAt));

                try {
                    AsteriskAccess::generateCallFile($call, $sleepNext);
                    $callsQueued++;
                    if ($attempt && class_exists("CampaignAttemptService")) {
                        CampaignAttemptService::markDispatched($attempt, null, null, (int) $sleepNext);
                    }
                } catch (Exception $e) {
                    if ($attemptId > 0 && class_exists("CampaignAttemptService")) {
                        CampaignAttemptService::markCancelled($attemptId, $e->getMessage());
                    }
                    if ($this->debug >= 1) {
                        echo "Error generating call file: " . $e->getMessage() . "\n";
                    }
                    continue;
                }
                $ids[] = $phone->id;
            }
            $this->passStats['calls'] += $callsQueued;
            $this->passStats['campaigns']++;
            if ($noTrunk > 0) {
                $this->passStats['noTrunk'] += $noTrunk;
                // These numbers are spent like dialed ones (pending, one try counted) without any call.
                Yii::log('MassiveCall: campaign ' . (int) $campaign->id . ': ' . $noTrunk . ' number(s) had no active trunk on their route and were not called.', CLogger::LEVEL_ERROR, 'massivecall');
            }
            if (strlen($reportValues)) {
                CampaignReport::insertReport(substr($reportValues, 0, -1));
            }
            if ($callsQueued === 0 && $idCampaign > 0) {
                echo Yii::t('zii', 'No calls could be queued. Check if the user plan has rates configured for these phone destinations and that an active trunk is available.') . "\n";
                return 1;
            }
            echo Yii::t(
                'zii',
                'Campaign "{campaign}" was processed. Calls queued: {count}.',
                [
                    '{campaign}' => $campaign->name,
                    '{count}'    => $callsQueued,
                ]
            ) . "\n\n";
            if ($idCampaign > 0) {
                return 0;
            }
        }
    }
}
