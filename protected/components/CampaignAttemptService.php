<?php
/**
 * Servicio para gestión y ciclo de vida de intentos de campaña y coordinación transaccional.
 *
 * MagnusBilling 8 - Campaign Optimizer
 */
class CampaignAttemptService
{
    /**
     * Genera un UUID versión 4 compatible con RFC 4122.
     *
     * @return string
     */
    public static function generateUuidV4()
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // versión 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variante RFC 4122

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Normaliza un número telefónico a formato canónico (solo dígitos).
     *
     * @param string $number
     * @return string
     */
    public static function normalizeCanonicalNumber($number)
    {
        $canonical = preg_replace('/[^0-9]/', '', (string) $number);
        return !empty($canonical) ? $canonical : trim((string) $number);
    }

    /**
     * Reserva un nuevo intento en pkg_campaign_optimizer_attempt previa comprobación
     * de elegibilidad y cupos diarios compartidos.
     *
     * @param int $idCampaign
     * @param int $idPhonenumber
     * @param int $idUserOwner
     * @param string $originalNumber
     * @param int|null $idTrunk
     * @param int|null $audioVersionId
     * @return CampaignOptimizerAttempt|null
     */
    public static function reserveAttempt($idCampaign, $idPhonenumber, $idUserOwner, $originalNumber, $idTrunk = null, $audioVersionId = null, $legacyNumber = null, array $context = null)
    {
        $quotaReserved = false;
        $localDate     = date('Y-m-d');
        $canonical     = self::normalizeCanonicalNumber($originalNumber);

        try {

            // 1. Evaluar elegibilidad mediante CampaignRestrictionService
            $eligibility = CampaignRestrictionService::checkEligibility(
                (int) $idCampaign,
                (int) $idPhonenumber,
                (int) $idUserOwner,
                (string) $originalNumber,
                $localDate,
                $legacyNumber,
                $context
            );

            // Si no es elegible y la campaña está en modo ACTIVE o ENFORCING, se rechaza la llamada
            if (!$eligibility['eligible'] && ($eligibility['mode'] === 'ACTIVE' || $eligibility['mode'] === 'ENFORCING')) {
                return null;
            }

            // 2. Reservar cupo diario
            $maxAttempts = 6;
            $config = ($context !== null && array_key_exists('config', $context))
                ? $context['config']
                : CampaignOptimizerConfig::model()->find('id_campaign = :c AND activated = 1', [':c' => (int) $idCampaign]);
            if ($config) {
                $maxAttempts = (int) $config->max_daily_attempts;
            }

            // La reserva es atómica en la base de datos: si otro marcador tomó el último cupo entre la
            // comprobación anterior y esta línea, aquí se rechaza. Un error al reservar también rechaza.
            $quotaReserved = CampaignRestrictionService::reserveQuota((int) $idUserOwner, $canonical, $localDate, $maxAttempts);
            if (!$quotaReserved && ($eligibility['mode'] === 'ACTIVE' || $eligibility['mode'] === 'ENFORCING')) {
                return null;
            }

            // 3. Crear registro de intento
            $uuid = self::generateUuidV4();
            $attempt = new CampaignOptimizerAttempt();
            $attempt->attempt_uuid = $uuid;
            $attempt->id_campaign = (int) $idCampaign;
            $attempt->id_phonenumber = (int) $idPhonenumber;
            $attempt->id_user_owner = (int) $idUserOwner;
            $attempt->original_number = (string) $originalNumber;
            $attempt->canonical_number = $canonical;
            $attempt->id_trunk = $idTrunk !== null ? (int) $idTrunk : null;
            $attempt->audio_version_id = $audioVersionId !== null ? (int) $audioVersionId : null;
            $attempt->status = 'RESERVED';
            $attempt->reserved_at = date('Y-m-d H:i:s');

            if (!$eligibility['eligible'] && $eligibility['mode'] === 'OBSERVATION') {
                $attempt->evidence_source = 'OBSERVATION_FLAG: ' . $eligibility['reason'];
            } elseif (!$quotaReserved && $eligibility['mode'] === 'OBSERVATION') {
                $attempt->evidence_source = 'OBSERVATION_FLAG: DAILY_LIMIT_REACHED';
            }

            if ($attempt->save()) {
                return $attempt;
            }

            // Sin intento guardado nadie liberaría después este cupo.
            if ($quotaReserved) {
                CampaignRestrictionService::releaseReservedQuota((int) $idUserOwner, $canonical, $localDate);
            }
            Yii::log('Failed to save CampaignOptimizerAttempt: ' . json_encode($attempt->getErrors()), CLogger::LEVEL_WARNING);
            return null;
        } catch (Exception $e) {
            if ($quotaReserved) {
                CampaignRestrictionService::releaseReservedQuota((int) $idUserOwner, $canonical, $localDate);
            }
            Yii::log('Exception in reserveAttempt: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return null;
        }
    }

    /**
     * Marca un intento como despachado al spooler de Asterisk y consolida el cupo.
     *
     * @param int|CampaignOptimizerAttempt $attemptId El intento recién reservado, o su id (se lee de la base)
     * @param string|null $uniqueid
     * @param int|null $idServer
     * @param int $delaySeconds Segundos hasta que Asterisk tomará el archivo .call (programado a futuro)
     * @return bool
     */
    public static function markDispatched($attemptId, $uniqueid = null, $idServer = null, $delaySeconds = 0)
    {
        try {
            // dispatched_at es la hora en que la llamada sale de verdad, no la de escritura del archivo.
            $now = date('Y-m-d H:i:s', time() + max(0, (int) $delaySeconds));
            if ($attemptId instanceof CampaignOptimizerAttempt) {
                $attempt   = $attemptId;
                $attemptId = (int) $attempt->id;
            } else {
                $attempt = CampaignOptimizerAttempt::model()->findByPk((int) $attemptId);
            }
            if ($attempt) {
                $localDate = date('Y-m-d', strtotime($attempt->reserved_at));
                CampaignRestrictionService::commitDispatchedQuota(
                    (int) $attempt->id_user_owner,
                    $attempt->canonical_number,
                    $localDate
                );
            }

            $sql = "UPDATE pkg_campaign_optimizer_attempt
                    SET status = 'DISPATCHED',
                        dispatched_at = :now,
                        uniqueid = COALESCE(:uniqueid, uniqueid),
                        id_server = COALESCE(:idServer, id_server)
                    WHERE id = :id";
            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':id', (int) $attemptId, PDO::PARAM_INT);
            $command->bindValue(':now', $now, PDO::PARAM_STR);
            $command->bindValue(':uniqueid', $uniqueid, $uniqueid !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $command->bindValue(':idServer', $idServer, $idServer !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            return $command->execute() > 0;
        } catch (Exception $e) {
            Yii::log('Error in markDispatched: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Marca un intento como cancelado antes de publicarse y libera el cupo reservado.
     *
     * @param int $attemptId
     * @param string|null $reason
     * @return bool
     */
    public static function markCancelled($attemptId, $reason = null)
    {
        try {
            return self::closeReservation((int) $attemptId, 'CANCEL', $reason);
        } catch (Exception $e) {
            Yii::log('Error in markCancelled: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Cierra las reservas que un marcador interrumpido dejó sin despachar y libera su cupo.
     * Quedan como UNKNOWN: no hubo llamada, así que no cuentan como fallo del contacto.
     *
     * @param int $olderThanSeconds
     * @return int Reservas cerradas
     */
    public static function expireStaleReservations($olderThanSeconds = 600)
    {
        $closed = 0;
        try {
            $ids = Yii::app()->db->createCommand(
                "SELECT id FROM pkg_campaign_optimizer_attempt
                 WHERE status = 'RESERVED' AND reserved_at < DATE_SUB(NOW(), INTERVAL :age SECOND)
                 ORDER BY id ASC LIMIT 1000"
            )->bindValue(':age', max(60, (int) $olderThanSeconds), PDO::PARAM_INT)->queryColumn();

            foreach ($ids as $id) {
                if (self::closeReservation((int) $id, 'UNKNOWN', 'STALE_RESERVATION')) {
                    $closed++;
                }
            }
        } catch (Exception $e) {
            Yii::log('Error in expireStaleReservations: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
        }
        return $closed;
    }

    /**
     * Cierra un intento que sigue RESERVED y libera su cupo una sola vez: el cupo solo se
     * libera si esta llamada fue la que cambió el estado.
     *
     * @return bool true si el intento estaba RESERVED y quedó cerrado
     */
    private static function closeReservation($attemptId, $status, $reason)
    {
        $db  = Yii::app()->db;
        $row = $db->createCommand(
            "SELECT a.id_user_owner, a.canonical_number, UNIX_TIMESTAMP(a.reserved_at) AS reserved_unix, c.mode, c.timezone
             FROM pkg_campaign_optimizer_attempt a
             LEFT JOIN pkg_campaign_optimizer_config c ON c.id_campaign = a.id_campaign AND c.activated = 1
             WHERE a.id = :id"
        )->bindValue(':id', (int) $attemptId, PDO::PARAM_INT)->queryRow();
        if (!$row) {
            return false;
        }

        $reason  = $reason !== null ? mb_substr((string) $reason, 0, 50) : null;
        $updated = $db->createCommand(
            "UPDATE pkg_campaign_optimizer_attempt
             SET status = :status, evidence_source = :reason, finalized_at = NOW()
             WHERE id = :id AND status = 'RESERVED'"
        )
            ->bindValue(':status', $status, PDO::PARAM_STR)
            ->bindValue(':reason', $reason, $reason !== null ? PDO::PARAM_STR : PDO::PARAM_NULL)
            ->bindValue(':id', (int) $attemptId, PDO::PARAM_INT)
            ->execute();
        if ($updated < 1) {
            return false;
        }

        CampaignRestrictionService::releaseReservedQuota(
            (int) $row['id_user_owner'],
            $row['canonical_number'],
            self::reservationLocalDate((int) $row['reserved_unix'], $row['mode'], $row['timezone'])
        );
        return true;
    }

    /**
     * Día local en el que se contó el cupo de una reserva: el de la zona horaria de la campaña
     * cuando su optimizador está en ACTIVE (así lo fija MassiveCall), y el del sistema en otro caso.
     * No depende de la zona horaria de la sesión que cierra la reserva.
     */
    private static function reservationLocalDate($reservedUnix, $mode, $timezone)
    {
        $zone     = LoadConfig::systemTimezone();
        $timezone = is_string($timezone) ? trim($timezone) : '';
        if (in_array($mode, ['ACTIVE', 'ENFORCING'], true) && $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)) {
            $zone = $timezone;
        }

        return (new DateTime('@' . (int) $reservedUnix))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
    }

    /**
     * Marca un intento como contestado y actualiza contadores agregados.
     *
     * @param int $attemptId
     * @param string|null $uniqueid
     * @return bool
     */
    public static function markAnswered($attemptId, $uniqueid = null)
    {
        return self::markFinalized($attemptId, 'ANSWERED', 16, '200', 'AGI_MASSIVE_CALL', $uniqueid);
    }

    /**
     * Marca un intento con su estado terminal definitivo y actualiza cuotas y analítica.
     *
     * @param int $attemptId
     * @param string $status
     * @param int|null $hangupcause
     * @param string|null $sipCode
     * @param string|null $evidenceSource
     * @param string|null $uniqueid
     * @return bool
     */
    public static function markFinalized($attemptId, $status, $hangupcause = null, $sipCode = null, $evidenceSource = null, $uniqueid = null)
    {
        try {
            $now = date('Y-m-d H:i:s');
            $normalizedStatus = ($status === 'TIMED_OUT') ? 'NOANSWER' : $status;
            if ($status === 'TIMED_OUT') {
                $hangupcause = $hangupcause ?? 19;
                $sipCode = $sipCode ?? '480';
            }

            $sql = "UPDATE pkg_campaign_optimizer_attempt
                    SET status = :status,
                        hangupcause = COALESCE(:hangupcause, hangupcause),
                        sip_code = COALESCE(:sipCode, sip_code),
                        evidence_source = COALESCE(:evidenceSource, evidence_source),
                        uniqueid = COALESCE(:uniqueid, uniqueid),
                        finalized_at = :now
                    WHERE id = :id";
            $command = Yii::app()->db->createCommand($sql);
            $command->bindValue(':id', (int) $attemptId, PDO::PARAM_INT);
            $command->bindValue(':status', $normalizedStatus, PDO::PARAM_STR);
            $command->bindValue(':hangupcause', $hangupcause, $hangupcause !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $command->bindValue(':sipCode', $sipCode, $sipCode !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $command->bindValue(':evidenceSource', $evidenceSource, $evidenceSource !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $command->bindValue(':uniqueid', $uniqueid, $uniqueid !== null ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $command->bindValue(':now', $now, PDO::PARAM_STR);
            $updated = $command->execute() > 0;

            $attempt = CampaignOptimizerAttempt::model()->findByPk((int) $attemptId);
            if ($attempt) {
                $localDate = date('Y-m-d', strtotime($attempt->reserved_at));
                CampaignRestrictionService::recordResultQuota(
                    (int) $attempt->id_user_owner,
                    $attempt->canonical_number,
                    $localDate,
                    $normalizedStatus
                );

                // Si es un fallo terminal, evaluar suspensión y registrar en pkg_campaign_failed_analytics y pkg_cdr_failed
                if (in_array($normalizedStatus, ['BUSY', 'NOANSWER', 'FAILED', 'CONGESTION', 'CANCEL'], true)) {
                    $isSuspended = self::checkAndApplyFailureSuspension($attempt);
                    if (class_exists('CampaignAnalyticsService')) {
                        CampaignAnalyticsService::recordFailedAttempt(
                            (int) $attempt->id_campaign,
                            $attempt->canonical_number,
                            $localDate,
                            $normalizedStatus,
                            $hangupcause,
                            $sipCode,
                            $isSuspended
                        );
                        CampaignAnalyticsService::ensureFailedCdrForAttempt((int) $attempt->id);
                    }
                }
            }

            return $updated;
        } catch (Exception $e) {
            Yii::log('Error in markFinalized: ' . $e->getMessage(), CLogger::LEVEL_ERROR);
            return false;
        }
    }

    /**
     * Evalúa si un contacto ha alcanzado el límite de fallos en el día local para aplicar suspensión.
     *
     * @param CampaignOptimizerAttempt $attempt
     * @return bool True si se aplicó suspensión, false de lo contrario
     */
    private static function checkAndApplyFailureSuspension($attempt)
    {
        try {
            $localDate = date('Y-m-d', strtotime($attempt->reserved_at));
            $config = CampaignOptimizerConfig::model()->find('id_campaign = :c AND activated = 1', [':c' => (int) $attempt->id_campaign]);
            $maxFailed = $config ? (int) $config->max_failed_attempts : 5;
            $timezone = $config ? $config->timezone : 'America/Bogota';

            // Contar fallos de hoy para este contacto en esta campaña.
            // Tras una reactivación manual solo cuentan los fallos posteriores a ella.
            $failCount = Yii::app()->db->createCommand(
                "SELECT COUNT(*) FROM pkg_campaign_optimizer_attempt a
                 LEFT JOIN pkg_campaign_optimizer_state react
                    ON react.id_campaign = a.id_campaign AND react.id_phonenumber = a.id_phonenumber
                   AND react.suspension_reason = 'MANUAL_REACTIVATION'
                 WHERE a.id_campaign = :c AND a.id_phonenumber = :p
                   AND a.status IN ('BUSY', 'NOANSWER', 'FAILED', 'CONGESTION', 'CANCEL', 'TIMED_OUT')
                   AND a.reserved_at >= :startDay AND a.reserved_at <= :endDay
                   AND (react.id IS NULL OR a.reserved_at > react.updated_at)"
            )->bindValues([
                ':c' => (int) $attempt->id_campaign,
                ':p' => (int) $attempt->id_phonenumber,
                ':startDay' => $localDate . ' 00:00:00',
                ':endDay'   => $localDate . ' 23:59:59',
            ])->queryScalar();

            if ($failCount !== false && (int) $failCount >= $maxFailed) {
                return (bool) CampaignRestrictionService::applyTemporarySuspension(
                    (int) $attempt->id_campaign,
                    (int) $attempt->id_phonenumber,
                    'MAX_FAILURES_REACHED (' . (int) $failCount . ' fails)',
                    $timezone
                );
            }
            return false;
        } catch (Exception $e) {
            Yii::log('Error checking failure suspension: ' . $e->getMessage(), CLogger::LEVEL_WARNING);
            return false;
        }
    }
}
