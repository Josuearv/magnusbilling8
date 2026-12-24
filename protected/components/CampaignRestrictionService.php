<?php
/**
 * Servicio para evaluación de elegibilidad, restricciones y gestión de cupos diarios compartidos.
 *
 * MagnusBilling 8 - Campaign Optimizer
 */
class CampaignRestrictionService
{
    /**
     * Evalúa si un contacto es elegible para ser marcado por la campaña.
     *
     * @param int $idCampaign
     * @param int $idPhonenumber
     * @param int $idUserOwner
     * @param string $destination
     * @param string|null $localDate
     * @return array ['eligible' => bool, 'reason' => string|null, 'mode' => string]
     */
    public static function checkEligibility($idCampaign, $idPhonenumber, $idUserOwner, $destination, $localDate = null, $legacyDestination = null, array $context = null)
    {
        // $context: lo que el llamador ya tiene cargado para todo un lote de la misma campaña.
        // 'config' es la configuración activa (false si no hay) y 'campaign' el modelo de la campaña.
        // 'states', 'daily' y 'dailyDate' vienen de preloadBatch(); lo que no esté ahí se consulta.
        // Antes las restricciones se guardaban con el prefijo de la troncal; se siguen reconociendo.
        $legacyDestination = ($legacyDestination !== null && (string) $legacyDestination !== '') ? (string) $legacyDestination : (string) $destination;

        $localDate = $localDate ?: date('Y-m-d');
        $canonical = CampaignAttemptService::normalizeCanonicalNumber($destination);

        // 1. Obtener configuración del optimizador para la campaña
        $config = ($context !== null && array_key_exists('config', $context))
            ? $context['config']
            : CampaignOptimizerConfig::model()->find('id_campaign = :c AND activated = 1', [':c' => (int) $idCampaign]);
        if (!$config) {
            return ['eligible' => true, 'reason' => null, 'mode' => 'NONE'];
        }

        $mode = ($config->mode === 'ENFORCING' || $config->mode === 'ACTIVE') ? 'ACTIVE' : $config->mode; // 'OBSERVATION' o 'ACTIVE'
        $maxAttempts = (int) $config->max_daily_attempts;

        // 2. Verificar estado de política de la campaña (pkg_campaign_optimizer_state)
        if ($context !== null && isset($context['states']) && array_key_exists((int) $idPhonenumber, $context['states'])) {
            $state = $context['states'][(int) $idPhonenumber] ?: null;
        } else {
            $state = CampaignOptimizerState::model()->find(
                'id_campaign = :c AND id_phonenumber = :p',
                [':c' => (int) $idCampaign, ':p' => (int) $idPhonenumber]
            );
        }

        if ($state) {
            if ($state->policy_status === 'ADMIN_RESTRICTED') {
                return ['eligible' => false, 'reason' => 'ADMIN_RESTRICTED', 'mode' => $mode];
            }
            if ($state->policy_status === 'TEMP_SUSPENDED') {
                if ($state->suspension_expires_at && strtotime($state->suspension_expires_at) > time()) {
                    return ['eligible' => false, 'reason' => 'TEMP_SUSPENDED', 'mode' => $mode];
                } else {
                    // La suspensión expiró, restaurar elegibilidad
                    $state->policy_status = 'ELIGIBLE';
                    $state->save();
                }
            }
        }

        // 3. Verificar límite de cupo diario compartido (pkg_campaign_optimizer_daily)
        // La cuenta precargada es solo un descarte temprano: quien decide es reserveQuota(), que es
        // atómica. Así un número repetido en el mismo lote sigue sin pasar del límite.
        if ($context !== null && isset($context['daily'], $context['dailyDate']) && $context['dailyDate'] === $localDate
            && ctype_digit((string) $canonical) && array_key_exists($canonical, $context['daily'])) {
            $daily = $context['daily'][$canonical];
        } else {
            $daily = Yii::app()->db->createCommand(
                "SELECT (reserved_count + initiated_count) AS total_today
                 FROM pkg_campaign_optimizer_daily
                 WHERE id_user_owner = :owner AND canonical_number = :canon AND local_date = :date"
            )->bindValues([
                ':owner' => (int) $idUserOwner,
                ':canon' => $canonical,
                ':date'  => $localDate,
            ])->queryScalar();
        }

        if ($daily !== false && (int) $daily >= $maxAttempts) {
            return ['eligible' => false, 'reason' => 'DAILY_LIMIT_REACHED', 'mode' => $mode];
        }

        // 4. Verificar restricciones de la campaña si restrict_phone está habilitado
        $campaign = ($context !== null && ! empty($context['campaign']))
            ? $context['campaign']
            : Campaign::model()->findByPk((int) $idCampaign);
        if ($campaign && $campaign->restrict_phone == 1) {
            $isRestrictedCampaign = Yii::app()->db->createCommand(
                "SELECT COUNT(*) FROM pkg_campaign_restrict_phone WHERE number = :dest"
            )->bindValue(':dest', $destination, PDO::PARAM_STR)->queryScalar();

            if ((int) $isRestrictedCampaign > 0) {
                return ['eligible' => false, 'reason' => 'CAMPAIGN_RESTRICT_PHONE', 'mode' => $mode];
            }
        }

        // 5. Verificar restricciones globales jerárquicas en pkg_restrict_phone
        // Reconoce dirección saliente (2 o 3), usuario propietario o admin (id_user = 1),
        // y coincidencia por longitud de prefijo descendente.
        $restrictedPhoneId = self::findGlobalRestriction((int) $idUserOwner, (string) $destination, $legacyDestination);

        if ($restrictedPhoneId) {
            return ['eligible' => false, 'reason' => 'GLOBAL_RESTRICT_PHONE', 'mode' => $mode];
        }

        return ['eligible' => true, 'reason' => null, 'mode' => $mode];
    }

    /**
     * Busca la regla de pkg_restrict_phone que impide llamar a un número (la más larga que coincida).
     *
     * Una regla aplica cuando su número es el comienzo del número marcado. Por eso solo pueden
     * coincidir los comienzos de ese número: nombrarlos deja a la base usar el índice de `number`
     * en vez de leer todas las reglas del cliente por cada llamada. La condición original se
     * mantiene tal cual; la lista solo acota dónde buscar.
     *
     * @return int|false id de la regla, o false si ninguna aplica
     */
    private static function findGlobalRestriction($idUserOwner, $destination, $legacyDestination)
    {
        $params = [':owner' => (int) $idUserOwner, ':dest' => $destination, ':legacy' => $legacyDestination];
        $narrow = '';

        // SUBSTRING cuenta caracteres y substr() bytes: solo coinciden con texto ASCII.
        if (! preg_match('/[^\x20-\x7E]/', $destination . $legacyDestination)) {
            $beginnings = ['' => true];
            foreach ([$destination, $legacyDestination] as $value) {
                for ($length = 1; $length <= strlen($value); $length++) {
                    $beginnings[substr($value, 0, $length)] = true;
                }
            }
            $marks = [];
            foreach (array_keys($beginnings) as $i => $beginning) {
                $marks[]          = ':b' . $i;
                $params[':b' . $i] = (string) $beginning;
            }
            $narrow = 'number IN (' . implode(', ', $marks) . ') AND ';
        }

        $command = Yii::app()->db->createCommand(
            "SELECT id FROM pkg_restrict_phone
             WHERE {$narrow}direction IN (2, 3)
               AND (id_user = :owner OR id_user = 1)
               AND (number = SUBSTRING(:dest, 1, LENGTH(number))
                    OR number = SUBSTRING(:legacy, 1, LENGTH(number)))
             ORDER BY LENGTH(number) DESC
             LIMIT 1"
        );
        foreach ($params as $name => $value) {
            $command->bindValue($name, $value, $name === ':owner' ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        return $command->queryScalar();
    }

    /**
     * Lee de una vez, para un lote de números de la misma campaña, lo que checkEligibility()
     * consultaría número por número: el estado de política de cada contacto y lo ya usado hoy
     * de su cupo. El resultado se añade al $context de checkEligibility() y reserveAttempt().
     *
     * @param int $idCampaign
     * @param int $idUserOwner
     * @param array $numbers [id de pkg_phonenumber => número]
     * @param string $localDate Día local de la campaña (Y-m-d)
     * @return array ['states' => [id => modelo|false], 'daily' => [número canónico => usados|false], 'dailyDate' => string]
     */
    public static function preloadBatch($idCampaign, $idUserOwner, array $numbers, $localDate)
    {
        $states = [];
        $daily  = [];
        foreach ($numbers as $idPhonenumber => $number) {
            $states[(int) $idPhonenumber] = false;
            $canonical                    = CampaignAttemptService::normalizeCanonicalNumber($number);
            if (ctype_digit((string) $canonical)) {
                $daily[$canonical] = false;
            }
        }

        foreach (array_chunk(array_keys($states), 1000) as $ids) {
            $criteria = new CDbCriteria();
            $criteria->addCondition('id_campaign = :campaign');
            $criteria->params[':campaign'] = (int) $idCampaign;
            $criteria->addInCondition('id_phonenumber', $ids);
            foreach (CampaignOptimizerState::model()->findAll($criteria) as $state) {
                $states[(int) $state->id_phonenumber] = $state;
            }
        }

        foreach (array_chunk(array_keys($daily), 1000) as $canonicals) {
            $marks  = [];
            $params = [':owner' => (int) $idUserOwner, ':date' => $localDate];
            foreach ($canonicals as $i => $canonical) {
                $marks[]          = ':n' . $i;
                $params[':n' . $i] = (string) $canonical;
            }
            $rows = Yii::app()->db->createCommand(
                'SELECT canonical_number, (reserved_count + initiated_count) AS total_today
                 FROM pkg_campaign_optimizer_daily
                 WHERE id_user_owner = :owner AND local_date = :date AND canonical_number IN (' . implode(', ', $marks) . ')'
            )->bindValues($params)->queryAll();
            foreach ($rows as $row) {
                if (array_key_exists($row['canonical_number'], $daily)) {
                    $daily[$row['canonical_number']] = (int) $row['total_today'];
                }
            }
        }

        return ['states' => $states, 'daily' => $daily, 'dailyDate' => $localDate];
    }

    /**
     * Reserva atómicamente un cupo diario en pkg_campaign_optimizer_daily.
     *
     * @param int $idUserOwner
     * @param string $canonicalNumber
     * @param string $localDate
     * @param int $maxAttempts
     * @return bool
     */
    public static function reserveQuota($idUserOwner, $canonicalNumber, $localDate, $maxAttempts = 6)
    {
        try {
            $sql = "INSERT INTO pkg_campaign_optimizer_daily 
                        (id_user_owner, canonical_number, local_date, reserved_count, initiated_count, failed_count, answered_count)
                    VALUES 
                        (:owner, :canon, :date, 1, 0, 0, 0)
                    ON DUPLICATE KEY UPDATE 
                        reserved_count = IF((reserved_count + initiated_count) < :maxAttempts, reserved_count + 1, reserved_count)";

            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':owner', (int) $idUserOwner, PDO::PARAM_INT);
            $command->bindValue(':canon', $canonicalNumber, PDO::PARAM_STR);
            $command->bindValue(':date', $localDate, PDO::PARAM_STR);
            $command->bindValue(':maxAttempts', (int) $maxAttempts, PDO::PARAM_INT);
            $affected = $command->execute();

            return $affected > 0;
        } catch (Exception $e) {
            Yii::log('Error in reserveQuota: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Consolida la reserva a intento iniciado una vez publicado el .call.
     *
     * @param int $idUserOwner
     * @param string $canonicalNumber
     * @param string $localDate
     * @return bool
     */
    public static function commitDispatchedQuota($idUserOwner, $canonicalNumber, $localDate)
    {
        try {
            $sql = "UPDATE pkg_campaign_optimizer_daily 
                    SET reserved_count = GREATEST(0, reserved_count - 1),
                        initiated_count = initiated_count + 1
                    WHERE id_user_owner = :owner AND canonical_number = :canon AND local_date = :date";

            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':owner', (int) $idUserOwner, PDO::PARAM_INT);
            $command->bindValue(':canon', $canonicalNumber, PDO::PARAM_STR);
            $command->bindValue(':date', $localDate, PDO::PARAM_STR);
            return $command->execute() > 0;
        } catch (Exception $e) {
            Yii::log('Error in commitDispatchedQuota: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Libera una reserva si falló la publicación del archivo .call.
     *
     * @param int $idUserOwner
     * @param string $canonicalNumber
     * @param string $localDate
     * @return bool
     */
    public static function releaseReservedQuota($idUserOwner, $canonicalNumber, $localDate)
    {
        try {
            $sql = "UPDATE pkg_campaign_optimizer_daily 
                    SET reserved_count = GREATEST(0, reserved_count - 1)
                    WHERE id_user_owner = :owner AND canonical_number = :canon AND local_date = :date";

            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':owner', (int) $idUserOwner, PDO::PARAM_INT);
            $command->bindValue(':canon', $canonicalNumber, PDO::PARAM_STR);
            $command->bindValue(':date', $localDate, PDO::PARAM_STR);
            return $command->execute() > 0;
        } catch (Exception $e) {
            Yii::log('Error in releaseReservedQuota: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Registra el resultado terminal de la llamada en los contadores agregados del día.
     *
     * @param int $idUserOwner
     * @param string $canonicalNumber
     * @param string $localDate
     * @param string $status 'ANSWERED' | 'BUSY' | 'NOANSWER' | 'FAILED' | 'CONGESTION'
     * @return bool
     */
    public static function recordResultQuota($idUserOwner, $canonicalNumber, $localDate, $status)
    {
        try {
            $isAnswered = ($status === 'ANSWERED') ? 1 : 0;
            $isFailed = in_array($status, ['BUSY', 'NOANSWER', 'FAILED', 'CONGESTION', 'CANCEL'], true) ? 1 : 0;

            $sql = "UPDATE pkg_campaign_optimizer_daily 
                    SET answered_count = answered_count + :isAns,
                        failed_count = failed_count + :isFail
                    WHERE id_user_owner = :owner AND canonical_number = :canon AND local_date = :date";

            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':owner', (int) $idUserOwner, PDO::PARAM_INT);
            $command->bindValue(':canon', $canonicalNumber, PDO::PARAM_STR);
            $command->bindValue(':date', $localDate, PDO::PARAM_STR);
            $command->bindValue(':isAns', $isAnswered, PDO::PARAM_INT);
            $command->bindValue(':isFail', $isFailed, PDO::PARAM_INT);
            return $command->execute() > 0;
        } catch (Exception $e) {
            Yii::log('Error in recordResultQuota: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Aplica suspensión temporal de contacto por fallos reiterados en el día local.
     *
     * @param int $idCampaign
     * @param int $idPhonenumber
     * @param string $reason
     * @param string|null $timezone
     * @return bool
     */
    public static function applyTemporarySuspension($idCampaign, $idPhonenumber, $reason, $timezone = null)
    {
        try {
            $timezone = $timezone ?: 'America/Mexico_City';
            $tz = new DateTimeZone($timezone);
            $nowLocal = new DateTime('now', $tz);
            // Expira a las 23:59:59 del día local
            $endOfDay = new DateTime($nowLocal->format('Y-m-d') . ' 23:59:59', $tz);
            $endOfDay->setTimezone(new DateTimeZone('UTC'));
            $expiresUtc = $endOfDay->format('Y-m-d H:i:s');

            $sql = "INSERT INTO pkg_campaign_optimizer_state 
                        (id_campaign, id_phonenumber, policy_status, suspension_reason, suspension_expires_at, updated_by)
                    VALUES 
                        (:c, :p, 'TEMP_SUSPENDED', :reason, :expires, 'SYSTEM')
                    ON DUPLICATE KEY UPDATE 
                        policy_status = 'TEMP_SUSPENDED',
                        suspension_reason = :reason,
                        suspension_expires_at = :expires,
                        updated_by = 'SYSTEM'";

            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':c', (int) $idCampaign, PDO::PARAM_INT);
            $command->bindValue(':p', (int) $idPhonenumber, PDO::PARAM_INT);
            $command->bindValue(':reason', $reason, PDO::PARAM_STR);
            $command->bindValue(':expires', $expiresUtc, PDO::PARAM_STR);
            return $command->execute() > 0;
        } catch (Exception $e) {
            Yii::log('Error in applyTemporarySuspension: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Reactiva manualmente un contacto en UNA campaña: solo toca las agendas asignadas
     * a esa campaña, nunca el mismo número en agendas de otras campañas o clientes.
     * La marca MANUAL_REACTIVATION hace que los fallos anteriores dejen de contar
     * para la suspensión automática.
     *
     * @param int $idCampaign
     * @param string $number
     * @param string $updatedBy
     * @return int Contactos de la campaña que tienen ese número (0 = no se reactivó nada)
     */
    public static function reactivateContact($idCampaign, $number, $updatedBy = 'ADMIN')
    {
        $idCampaign = (int) $idCampaign;
        $canonical  = CampaignAttemptService::normalizeCanonicalNumber($number);
        $db         = Yii::app()->db;

        // execute() solo cuenta filas modificadas; un contacto que ya estaba activo también cuenta.
        $contacts = (int) $db->createCommand(
            "SELECT COUNT(*) FROM pkg_phonenumber p
             INNER JOIN pkg_campaign_phonebook cp ON cp.id_phonebook = p.id_phonebook
             WHERE cp.id_campaign = :c AND (p.number = :num OR p.number = :canon)"
        )->bindValues([':c' => $idCampaign, ':num' => (string) $number, ':canon' => $canonical])->queryScalar();
        if ($contacts < 1) {
            return 0;
        }

        $transaction = $db->beginTransaction();
        try {
            $db->createCommand(
                "INSERT INTO pkg_campaign_optimizer_state
                    (id_campaign, id_phonenumber, policy_status, suspension_reason, suspension_expires_at, updated_by)
                 SELECT cp.id_campaign, p.id, 'ELIGIBLE', 'MANUAL_REACTIVATION', NULL, :u
                 FROM pkg_phonenumber p
                 INNER JOIN pkg_campaign_phonebook cp ON cp.id_phonebook = p.id_phonebook
                 WHERE cp.id_campaign = :c AND (p.number = :num OR p.number = :canon)
                 ON DUPLICATE KEY UPDATE
                    policy_status = 'ELIGIBLE',
                    suspension_reason = 'MANUAL_REACTIVATION',
                    suspension_expires_at = NULL,
                    updated_by = VALUES(updated_by),
                    updated_at = CURRENT_TIMESTAMP"
            )->bindValues([':u' => (string) $updatedBy, ':c' => $idCampaign, ':num' => (string) $number, ':canon' => $canonical])->execute();

            $db->createCommand(
                "UPDATE pkg_phonenumber p
                 INNER JOIN pkg_campaign_phonebook cp ON cp.id_phonebook = p.id_phonebook
                 SET p.status = 1, p.try = 0
                 WHERE cp.id_campaign = :c AND (p.number = :num OR p.number = :canon)"
            )->bindValues([':c' => $idCampaign, ':num' => (string) $number, ':canon' => $canonical])->execute();

            $db->createCommand(
                "UPDATE pkg_campaign_failed_analytics SET status_cache = 'ACTIVE'
                 WHERE id_campaign = :c AND canonical_number = :canon"
            )->bindValues([':c' => $idCampaign, ':canon' => $canonical])->execute();

            $transaction->commit();
            return $contacts;
        } catch (Exception $e) {
            $transaction->rollback();
            throw $e;
        }
    }

    /**
     * Restringe de forma permanente un número para el cliente dueño de la campaña:
     * la restricción se guarda a su nombre y solo se bloquean sus agendas y campañas.
     *
     * @param int $idCampaign
     * @param string $number
     * @param string $updatedBy
     * @return bool False si la campaña no existe
     */
    public static function restrictContact($idCampaign, $number, $updatedBy = 'ADMIN')
    {
        $idCampaign = (int) $idCampaign;
        $canonical  = CampaignAttemptService::normalizeCanonicalNumber($number);
        $db         = Yii::app()->db;

        $owner = (int) $db->createCommand('SELECT id_user FROM pkg_campaign WHERE id = :c')
            ->bindValue(':c', $idCampaign, PDO::PARAM_INT)
            ->queryScalar();
        if ($owner < 1) {
            return false;
        }

        $transaction = $db->beginTransaction();
        try {
            $exists = (int) $db->createCommand(
                'SELECT COUNT(*) FROM pkg_restrict_phone WHERE number = :canon AND id_user = :owner AND direction = 3'
            )->bindValues([':canon' => $canonical, ':owner' => $owner])->queryScalar();

            if (! $exists) {
                $db->createCommand(
                    'INSERT INTO pkg_restrict_phone (number, id_user, direction) VALUES (:canon, :owner, 3)'
                )->bindValues([':canon' => $canonical, ':owner' => $owner])->execute();
            }

            $db->createCommand(
                "UPDATE pkg_phonenumber p
                 INNER JOIN pkg_phonebook b ON b.id = p.id_phonebook
                 SET p.status = 4
                 WHERE (p.number = :num OR p.number = :canon)
                   AND (b.id_user = :owner
                        -- agendas de otro usuario que usan las campañas de este cliente
                        OR b.id IN (SELECT cp.id_phonebook FROM pkg_campaign_phonebook cp
                                    INNER JOIN pkg_campaign c ON c.id = cp.id_campaign
                                    WHERE c.id_user = :owner2))"
            )->bindValues([':owner' => $owner, ':owner2' => $owner, ':num' => (string) $number, ':canon' => $canonical])->execute();

            $db->createCommand(
                "INSERT INTO pkg_campaign_optimizer_state
                    (id_campaign, id_phonenumber, policy_status, suspension_reason, suspension_expires_at, updated_by)
                 SELECT cp.id_campaign, p.id, 'ADMIN_RESTRICTED', 'MANUAL_RESTRICTION', NULL, :u
                 FROM pkg_phonenumber p
                 INNER JOIN pkg_campaign_phonebook cp ON cp.id_phonebook = p.id_phonebook
                 INNER JOIN pkg_campaign c ON c.id = cp.id_campaign
                 WHERE c.id_user = :owner AND (p.number = :num OR p.number = :canon)
                 ON DUPLICATE KEY UPDATE
                    policy_status = 'ADMIN_RESTRICTED',
                    suspension_reason = 'MANUAL_RESTRICTION',
                    suspension_expires_at = NULL,
                    updated_by = VALUES(updated_by)"
            )->bindValues([':u' => (string) $updatedBy, ':owner' => $owner, ':num' => (string) $number, ':canon' => $canonical])->execute();

            $db->createCommand(
                "UPDATE pkg_campaign_failed_analytics fa
                 INNER JOIN pkg_campaign c ON c.id = fa.id_campaign
                 SET fa.status_cache = 'ADMIN_RESTRICTED'
                 WHERE c.id_user = :owner AND fa.canonical_number = :canon"
            )->bindValues([':owner' => $owner, ':canon' => $canonical])->execute();

            $transaction->commit();
            return true;
        } catch (Exception $e) {
            $transaction->rollback();
            throw $e;
        }
    }
}
