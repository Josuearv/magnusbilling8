<?php
/**
 * Hook ejecutado antes de generar el archivo .call en MassiveCallCommand.
 *
 * Si el Caller ID de la campaña es 'DYNAMIC', asigna uno aleatorio entre los Caller ID
 * activos del cliente dueño de la campaña (pkg_callerid.id_user). Nunca toma números
 * de otro cliente. Un Caller ID fijo se respeta tal cual.
 *
 * El valor elegido se escribe en $campaign->callerid, así que la campaña deja de decir
 * 'DYNAMIC' tras la primera llamada: por eso se recuerda aparte qué campañas rotan.
 *
 * Los Caller ID del dueño se leen una vez por campaña en cada pasada y se elige en memoria.
 */

if (! isset($dynamicCallerIdCampaigns)) {
    $dynamicCallerIdCampaigns = [];
}

if (strtoupper(trim((string) $campaign->callerid)) === 'DYNAMIC') {
    $dynamicCallerIdCampaigns[(int) $campaign->id] = true;
}

if (isset($dynamicCallerIdCampaigns[(int) $campaign->id])) {

    if (! isset($dynamicCallerIdPool[(int) $campaign->id])) {
        $dynamicCallerIdPool[(int) $campaign->id] = array_values(array_filter(Yii::app()->db->createCommand(
            "SELECT cid FROM pkg_callerid WHERE id_user = :id_user AND activated IN ('1', 't')"
        )->bindValue(':id_user', (int) $campaign->id_user, PDO::PARAM_INT)->queryColumn(), 'strlen'));
    }
    $pool = $dynamicCallerIdPool[(int) $campaign->id];

    if ($pool) {
        $campaign->callerid = $pool[mt_rand(0, count($pool) - 1)];
    } else {
        // Sin números propios la llamada sale sin Caller ID: 'DYNAMIC' no es un número válido.
        $campaign->callerid = '';
        if (isset($this->debug) && $this->debug >= 1) {
            echo "MassiveCallBeforeDial: campaign " . (int) $campaign->id . " is DYNAMIC but its owner has no active Caller ID in pkg_callerid\n";
        }
    }
}
