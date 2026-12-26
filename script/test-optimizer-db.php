<?php
/**
 * Database regression tests for massive-call and Campaign Optimizer fixes.
 *
 * Run: php script/test-optimizer-db.php
 *
 * It needs a MariaDB database loaded from script/database.sql and DELETES rows
 * from the campaign tables, so it refuses to run unless the database named in
 * /etc/asterisk/res_config_mysql.conf ends in "_test". Never point it at a
 * production database.
 */

$root = dirname(__DIR__);
$ini  = @parse_ini_file('/etc/asterisk/res_config_mysql.conf');
if (! $ini || ! preg_match('/_test$/', (string) ($ini['dbname'] ?? ''))) {
    fwrite(STDERR, "Refusing to run: dbname in /etc/asterisk/res_config_mysql.conf must end in _test\n");
    exit(2);
}

defined('YII_DEBUG') or define('YII_DEBUG', false);
require_once $root . '/yii/framework/yii.php';
Yii::createConsoleApplication($root . '/protected/config/cron.php');
chdir($root);

$failures = 0;

function check($name, $condition, $detail = '')
{
    global $failures;
    if ($condition) {
        echo "ok   - $name\n";
        return;
    }
    $failures++;
    echo "FAIL - $name\n" . ($detail !== '' ? "       $detail\n" : '');
}

function db()
{
    return Yii::app()->db;
}

function scalar($sql, $params = [])
{
    return db()->createCommand($sql)->queryScalar($params);
}

function run($sql, $params = [])
{
    return db()->createCommand($sql)->execute($params);
}

function resetData()
{
    run('SET FOREIGN_KEY_CHECKS = 0');
    foreach ([
        'pkg_campaign_optimizer_attempt', 'pkg_campaign_optimizer_state', 'pkg_campaign_optimizer_daily',
        'pkg_campaign_optimizer_config', 'pkg_campaign_failed_analytics', 'pkg_campaign_report',
        'pkg_campaign_optimizer_schedule', 'pkg_campaign_optimizer_audio',
        'pkg_cdr_failed', 'pkg_restrict_phone', 'pkg_campaign_phonebook', 'pkg_phonenumber',
        'pkg_phonebook', 'pkg_campaign',
    ] as $table) {
        run("DELETE FROM $table");
    }
    run('DELETE FROM pkg_user WHERE id > 1');
    run('SET FOREIGN_KEY_CHECKS = 1');
}

function addUser($id, $username)
{
    run(
        "INSERT INTO pkg_user (id, id_user, id_group, username, password, credit, active, callingcard_pin) VALUES (:id, 1, 3, :u, 'x', 100, 1, :pin)",
        [':id' => $id, ':u' => $username, ':pin' => 100000 + $id]
    );
}

function addPhonebook($id, $idUser)
{
    run("INSERT INTO pkg_phonebook (id, id_user, name, status) VALUES (:id, :u, :n, 1)", [':id' => $id, ':u' => $idUser, ':n' => "book$id"]);
}

function addCampaign($id, $idUser, array $phonebooks, array $extra = [])
{
    $columns = array_merge(['id' => $id, 'id_user' => $idUser, 'name' => "camp$id", 'status' => 1], $extra);
    $names   = implode(',', array_map(function ($c) { return "`$c`"; }, array_keys($columns)));
    $marks   = implode(',', array_map(function ($c) { return ":$c"; }, array_keys($columns)));
    $params  = [];
    foreach ($columns as $k => $v) {
        $params[":$k"] = $v;
    }
    run("INSERT INTO pkg_campaign ($names) VALUES ($marks)", $params);
    foreach ($phonebooks as $idPhonebook) {
        run("INSERT INTO pkg_campaign_phonebook (id_campaign, id_phonebook) VALUES (:c, :p)", [':c' => $id, ':p' => $idPhonebook]);
    }
}

function addNumber($id, $idPhonebook, $number, $status, $try = 1)
{
    run(
        // MassiveCall only dials numbers created before "now".
        "INSERT INTO pkg_phonenumber (id, id_phonebook, number, status, try, creationdate) VALUES (:id, :p, :n, :s, :t, NOW() - INTERVAL 1 DAY)",
        [':id' => $id, ':p' => $idPhonebook, ':n' => $number, ':s' => $status, ':t' => $try]
    );
}

/** Plan, rate and trunk so that MassiveCall can route 57... numbers through a trunk with a tech prefix. */
function addRouting($trunkPrefix)
{
    run('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['pkg_rate', 'pkg_trunk_group_trunk', 'pkg_trunk_group', 'pkg_trunk', 'pkg_provider', 'pkg_prefix', 'pkg_plan'] as $table) {
        run("DELETE FROM $table");
    }
    run('SET FOREIGN_KEY_CHECKS = 1');
    run("INSERT INTO pkg_plan (id, id_user, name) VALUES (5, 1, 'plan5')");
    run("INSERT INTO pkg_prefix (id, prefix, destination) VALUES (5, '57', 'Colombia')");
    run("INSERT INTO pkg_provider (id, provider_name) VALUES (5, 'prov5')");
    run(
        "INSERT INTO pkg_trunk (id, id_provider, trunkcode, trunkprefix, removeprefix, host, fromdomain, providertech, providerip, user, secret, allow, link_sms, sms_res, language, status)
         VALUES (5, 5, 'trunk5', :prefix, '', 'h', '', 'PJSIP', 'h', '', '', 'g729', '', '', '', 1)",
        [':prefix' => $trunkPrefix]
    );
    run("INSERT INTO pkg_trunk_group (id, name, type) VALUES (5, 'group5', 1)");
    run("INSERT INTO pkg_trunk_group_trunk (id_trunk_group, id_trunk) VALUES (5, 5)");
    run("INSERT INTO pkg_rate (id_plan, id_trunk_group, id_prefix, status) VALUES (5, 5, 5, 1)");
    run("UPDATE pkg_user SET id_plan = 5, credit = 100 WHERE id = 1");
}

function addAudio($idCampaign)
{
    @mkdir('/usr/local/src/magnus/sounds', 0777, true);
    file_put_contents("/usr/local/src/magnus/sounds/idCampaign_$idCampaign.wav", 'RIFF');
}

function clearSpool()
{
    @mkdir('/var/spool/asterisk/outgoing', 0777, true);
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        unlink($file);
    }
}

function allDays()
{
    return ['monday' => 1, 'tuesday' => 1, 'wednesday' => 1, 'thursday' => 1, 'friday' => 1, 'saturday' => 1, 'sunday' => 1];
}

/** Two timezones at least four hours apart whose local time is far from midnight. */
function pickDistantTimezones()
{
    $zones = ['America/Bogota', 'Asia/Tokyo', 'Europe/Madrid', 'Asia/Kolkata', 'Pacific/Auckland', 'America/Los_Angeles', 'Asia/Dubai'];
    $ok    = [];
    foreach ($zones as $zone) {
        $now  = new DateTime('now', new DateTimeZone($zone));
        $hour = (int) $now->format('G');
        if ($hour >= 2 && $hour <= 21) {
            $ok[$zone] = $now;
        }
    }
    foreach ($ok as $a => $nowA) {
        foreach ($ok as $b => $nowB) {
            $diff = abs((int) $nowA->getOffset() - (int) $nowB->getOffset());
            if ($diff >= 4 * 3600 && $diff <= 20 * 3600) {
                return [$a, $b];
            }
        }
    }
    throw new RuntimeException('No timezone pair available for the test');
}

function windowAround($zone)
{
    $now = new DateTime('now', new DateTimeZone($zone));
    return [
        'daily_start_time' => (clone $now)->modify('-1 hour')->format('H:i:s'),
        'daily_stop_time'  => (clone $now)->modify('+1 hour')->format('H:i:s'),
    ];
}

function addOptimizerConfig($idCampaign, $mode = 'ACTIVE', array $extra = [])
{
    $columns = array_merge(['id_campaign' => $idCampaign, 'activated' => 1, 'mode' => $mode], $extra);
    $names   = implode(',', array_map(function ($c) { return "`$c`"; }, array_keys($columns)));
    $marks   = implode(',', array_map(function ($c) { return ":$c"; }, array_keys($columns)));
    $params  = [];
    foreach ($columns as $k => $v) {
        $params[":$k"] = $v;
    }
    run("INSERT INTO pkg_campaign_optimizer_config ($names) VALUES ($marks)", $params);
}

function numberStatus($id)
{
    return (int) scalar('SELECT status FROM pkg_phonenumber WHERE id = :id', [':id' => $id]);
}

function runCommand($name, $argument = '')
{
    @mkdir('/var/run/magnus', 0777, true);
    // A stale PID file whose number was reused by another process makes the command exit silently.
    array_map('unlink', glob('/var/run/magnus/*Pid.php') ?: []);
    exec('php cron.php ' . escapeshellarg($name) . ($argument !== '' ? ' ' . escapeshellarg($argument) : '') . ' 2>&1', $output, $code);
    return [$code, implode("\n", $output)];
}

// ---------------------------------------------------------------------------
// Auto-reprocess with an ACTIVE optimizer configuration
// ---------------------------------------------------------------------------
resetData();
addPhonebook(10, 1);
addCampaign(20, 1, [10], ['auto_reprocess' => 1]);
addOptimizerConfig(20, 'ACTIVE', ['max_daily_attempts' => 3]);
addNumber(101, 10, '573001110001', 2);
addNumber(102, 10, '573001110002', 2);
addNumber(103, 10, '573001110003', 2);
run("INSERT INTO pkg_campaign_optimizer_state (id_campaign, id_phonenumber, policy_status) VALUES (20, 102, 'ADMIN_RESTRICTED')");
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573001110003', CURDATE(), 0, 3)");

list($code, $output) = runCommand('PhoneBooksReprocess');
check('auto-reprocess runs without SQL errors', $code === 0 && stripos($output, 'exception') === false && stripos($output, 'Unknown column') === false, $output);
check('auto-reprocess reactivates an eligible number', numberStatus(101) === 1, 'status=' . numberStatus(101));
check('auto-reprocess leaves a restricted number alone', numberStatus(102) === 2, 'status=' . numberStatus(102));
check('auto-reprocess leaves a number with exhausted quota alone', numberStatus(103) === 2, 'status=' . numberStatus(103));

// With the daily limits enforced, a list that ran out starts again with everything already dialed:
// answered (3) and answering machine (5) too, never the disabled (0) or blocked (4) numbers.
resetData();
addPhonebook(10, 1);
addPhonebook(11, 1);
addPhonebook(12, 1);
addCampaign(20, 1, [10], ['auto_reprocess' => 1]);
addOptimizerConfig(20, 'ACTIVE', ['max_daily_attempts' => 3]);
addCampaign(21, 1, [11], ['auto_reprocess' => 1]);
addCampaign(22, 1, [12], ['auto_reprocess' => 1]);
addOptimizerConfig(22, 'ACTIVE', ['max_daily_attempts' => 3]);
foreach ([0, 2, 3, 4, 5] as $status) {
    addNumber(110 + $status, 10, '57300111011' . $status, $status);
    addNumber(120 + $status, 11, '57300111012' . $status, $status);
}
addNumber(118, 10, '573001110118', 3);
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573001110118', CURDATE(), 0, 3)");
addNumber(131, 12, '573001110131', 1);
addNumber(133, 12, '573001110133', 3);
runCommand('PhoneBooksReprocess');
$statuses = function (array $ids) {
    return implode(',', array_map('numberStatus', $ids));
};
check('a finished list with daily limits starts again with every dialed number', $statuses([110, 112, 113, 114, 115]) === '0,1,1,4,1', $statuses([110, 112, 113, 114, 115]));
check('but not with a number that used up its calls of today', numberStatus(118) === 3, 'status=' . numberStatus(118));
check('without daily limits only the pending numbers come back', $statuses([120, 122, 123, 124, 125]) === '0,1,3,4,5', $statuses([120, 122, 123, 124, 125]));
check('a list that still has active numbers does not start again', numberStatus(133) === 3, 'status=' . numberStatus(133));

// ---------------------------------------------------------------------------
// Manual "Reprocess" scope
// ---------------------------------------------------------------------------
Yii::import('application.controllers.PhoneNumberController');
$byBook   = json_decode('[{"type":"numeric","comparison":"eq","value":10,"field":"id_phonebook"}]');
$byStatus = json_decode('[{"type":"numeric","comparison":"eq","value":3,"field":"status"}]');
check('manual reprocess is refused without a filter', PhoneNumberController::reprocessScope(null) === null && PhoneNumberController::reprocessScope([]) === null);
check('manual reprocess touches only pending numbers by default', PhoneNumberController::reprocessScope($byBook) === 't.status = 2', var_export(PhoneNumberController::reprocessScope($byBook), true));
check('manual reprocess never reactivates restricted numbers', PhoneNumberController::reprocessScope($byStatus) === 't.status != 4', var_export(PhoneNumberController::reprocessScope($byStatus), true));

// ---------------------------------------------------------------------------
// MassiveCall: every campaign is scheduled in its own timezone
// ---------------------------------------------------------------------------
resetData();
list($zoneA, $zoneB) = pickDistantTimezones();
$wide                = ['startingdate' => '2000-01-01 00:00:00', 'expirationdate' => '2037-01-01 00:00:00', 'type' => 1, 'frequency' => 3];
addPhonebook(11, 1);
addPhonebook(12, 1);
addCampaign(41, 1, [11], array_merge($wide, allDays(), windowAround($zoneA)));
addCampaign(42, 1, [12], array_merge($wide, allDays(), windowAround($zoneB)));
addOptimizerConfig(41, 'ACTIVE', ['timezone' => $zoneA]);
addOptimizerConfig(42, 'ACTIVE', ['timezone' => $zoneB]);
@unlink('/usr/local/src/magnus/sounds/idCampaign_41.wav');
@unlink('/usr/local/src/magnus/sounds/idCampaign_42.wav');

list($code, $output) = runCommand('MassiveCall', 'log');
check(
    "campaigns in $zoneA and $zoneB are both inside their own calling window",
    strpos($output, 'SEARCH NUMBER IN CAMPAIGN camp41') !== false && strpos($output, 'SEARCH NUMBER IN CAMPAIGN camp42') !== false,
    $output
);

// In OBSERVATION the optimizer timezone must not move the campaign's calling window.
resetData();
LoadConfig::getConfig();
$systemZone = date_default_timezone_get();
$systemNow  = new DateTime('now', new DateTimeZone($systemZone));
$farZone    = null;
foreach (['Asia/Tokyo', 'America/Los_Angeles', 'Europe/Madrid', 'Pacific/Auckland', 'America/Bogota'] as $zone) {
    $diff = abs($systemNow->getOffset() - (new DateTime('now', new DateTimeZone($zone)))->getOffset()) % 86400;
    if ($diff >= 4 * 3600 && $diff <= 20 * 3600) {
        $farZone = $zone;
        break;
    }
}
$secondOfDay = (int) $systemNow->format('G') * 3600 + (int) $systemNow->format('i') * 60;
addPhonebook(13, 1);
addCampaign(43, 1, [13], array_merge($wide, allDays(), [
    'daily_start_time' => gmdate('H:i:s', max(0, $secondOfDay - 3600)),
    'daily_stop_time'  => gmdate('H:i:s', min(86399, $secondOfDay + 3600)),
]));
addOptimizerConfig(43, 'OBSERVATION', ['timezone' => $farZone]);
@unlink('/usr/local/src/magnus/sounds/idCampaign_43.wav');
list($code, $output) = runCommand('MassiveCall', 'log');
check(
    "an OBSERVATION config in $farZone does not move a campaign scheduled in $systemZone",
    strpos($output, 'SEARCH NUMBER IN CAMPAIGN camp43') !== false,
    $output
);

// ---------------------------------------------------------------------------
// MassiveCall: quota uses the dialed number without the trunk prefix,
// and each attempt is timed from when its call file is scheduled to leave
// ---------------------------------------------------------------------------
resetData();
addRouting('99');
clearSpool();
addPhonebook(13, 1);
addCampaign(50, 1, [13], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59']));
addOptimizerConfig(50, 'OBSERVATION', ['enable_audio_rotation' => 0]);
addAudio(50);
addNumber(201, 13, '573001230001', 1, 0);
addNumber(202, 13, '573001230002', 1, 0);
addNumber(203, 13, '573001230003', 1, 0);

list($code, $output) = runCommand('MassiveCall');
$callFiles           = glob('/var/spool/asterisk/outgoing/*.call') ?: [];
$callFileText        = implode("\n", array_map('file_get_contents', $callFiles));
check('three calls were queued', count($callFiles) === 3, "exit=$code output=[$output]");
check('the channel still carries the trunk prefix', strpos($callFileText, 'PJSIP/99573001230001@trunk5') !== false, $callFileText);

$storedNumbers = db()->createCommand('SELECT DISTINCT canonical_number FROM pkg_campaign_optimizer_attempt ORDER BY canonical_number')->queryColumn();
check(
    'attempts are stored under the number without the trunk prefix',
    $storedNumbers === ['573001230001', '573001230002', '573001230003'],
    implode(',', $storedNumbers)
);
$quotaNumbers = db()->createCommand('SELECT canonical_number FROM pkg_campaign_optimizer_daily ORDER BY canonical_number')->queryColumn();
check(
    'daily quota is counted under the number without the trunk prefix',
    $quotaNumbers === ['573001230001', '573001230002', '573001230003'],
    implode(',', $quotaNumbers)
);

$spread = (int) scalar('SELECT TIMESTAMPDIFF(SECOND, MIN(dispatched_at), MAX(dispatched_at)) FROM pkg_campaign_optimizer_attempt');
check('dispatch time follows the call file schedule (20 s apart at frequency 3)', $spread >= 38, "spread={$spread}s");

// 65 seconds later: only the first call (scheduled at +1 s) has had its full minute.
run('UPDATE pkg_campaign_optimizer_attempt SET reserved_at = reserved_at - INTERVAL 65 SECOND, dispatched_at = dispatched_at - INTERVAL 65 SECOND');
run('UPDATE pkg_campaign_report SET unix_timestamp = unix_timestamp - 65');
LoadConfig::getConfig();
CampaignResultAdapter::reconcileDispatchedAttempts(500);
$byStatus = [];
foreach (db()->createCommand('SELECT status, COUNT(*) c FROM pkg_campaign_optimizer_attempt GROUP BY status')->queryAll() as $row) {
    $byStatus[$row['status']] = (int) $row['c'];
}
check(
    'only calls past their own minute are timed out as NOANSWER',
    ($byStatus['NOANSWER'] ?? 0) === 1 && ($byStatus['DISPATCHED'] ?? 0) === 2,
    json_encode($byStatus)
);

// ---------------------------------------------------------------------------
// "Reactivate" and "Restrict" from the failed analytics window
// ---------------------------------------------------------------------------
function addFailedAttempt($idCampaign, $idPhonenumber, $idOwner, $number, $reservedSql)
{
    run(
        "INSERT INTO pkg_campaign_optimizer_attempt
            (attempt_uuid, id_campaign, id_phonenumber, id_user_owner, original_number, canonical_number, status, hangupcause, sip_code, reserved_at, dispatched_at, finalized_at)
         VALUES (UUID(), :c, :p, :o, :n, :n2, 'NOANSWER', 19, '480', $reservedSql, $reservedSql, $reservedSql)",
        [':c' => $idCampaign, ':p' => $idPhonenumber, ':o' => $idOwner, ':n' => $number, ':n2' => $number]
    );
}

function stateOf($idCampaign, $idPhonenumber)
{
    return (string) scalar(
        'SELECT policy_status FROM pkg_campaign_optimizer_state WHERE id_campaign = :c AND id_phonenumber = :p',
        [':c' => $idCampaign, ':p' => $idPhonenumber]
    );
}

function cacheOf($idCampaign)
{
    return (string) scalar('SELECT status_cache FROM pkg_campaign_failed_analytics WHERE id_campaign = :c', [':c' => $idCampaign]);
}

function twoClientsSharingANumber()
{
    resetData();
    LoadConfig::getConfig();
    addUser(2, 'clientA');
    addUser(3, 'clientB');
    addPhonebook(21, 2);
    addPhonebook(22, 3);
    addCampaign(61, 2, [21]);
    addCampaign(62, 3, [22]);
    addOptimizerConfig(61, 'ACTIVE', ['max_failed_attempts' => 2]);
    addOptimizerConfig(62, 'ACTIVE', ['max_failed_attempts' => 2]);
    addNumber(301, 21, '573009990001', 2);
    addNumber(302, 22, '573009990001', 2);
    foreach ([[61, 301], [62, 302]] as $pair) {
        run(
            "INSERT INTO pkg_campaign_optimizer_state (id_campaign, id_phonenumber, policy_status, suspension_reason, suspension_expires_at)
             VALUES (:c, :p, 'TEMP_SUSPENDED', 'MAX_FAILURES_REACHED (2 fails)', NOW() + INTERVAL 2 HOUR)",
            [':c' => $pair[0], ':p' => $pair[1]]
        );
        run(
            "INSERT INTO pkg_campaign_failed_analytics (id_campaign, canonical_number, local_date, total_fails, fails_noanswer, last_attempt_at, status_cache)
             VALUES (:c, '573009990001', CURDATE(), 2, 2, NOW(), 'TEMP_SUSPENDED')",
            [':c' => $pair[0]]
        );
    }
    // Two failures today, recorded before any manual action.
    addFailedAttempt(61, 301, 2, '573009990001', 'NOW() - INTERVAL 30 SECOND');
    addFailedAttempt(61, 301, 2, '573009990001', 'NOW() - INTERVAL 20 SECOND');
}

twoClientsSharingANumber();
CampaignRestrictionService::reactivateContact(61, '573009990001', 'tester');
check('reactivate restores the contact in its own campaign', stateOf(61, 301) === 'ELIGIBLE' && numberStatus(301) === 1 && cacheOf(61) === 'ACTIVE', stateOf(61, 301) . '/' . numberStatus(301) . '/' . cacheOf(61));
check('reactivate does not touch the same number of another client', stateOf(62, 302) === 'TEMP_SUSPENDED' && numberStatus(302) === 2 && cacheOf(62) === 'TEMP_SUSPENDED', stateOf(62, 302) . '/' . numberStatus(302) . '/' . cacheOf(62));

CampaignAnalyticsService::syncAllAnalyticsAndFailedCdr(0);
check('a manual reactivation survives the next sync', stateOf(61, 301) === 'ELIGIBLE', stateOf(61, 301));

// One more failure, finalized through the per-attempt path: 1 failure since the reactivation, limit is 2.
run(
    "INSERT INTO pkg_campaign_optimizer_attempt (attempt_uuid, id_campaign, id_phonenumber, id_user_owner, original_number, canonical_number, status, reserved_at, dispatched_at)
     VALUES (UUID(), 61, 301, 2, '573009990001', '573009990001', 'DISPATCHED', NOW() + INTERVAL 2 SECOND, NOW() + INTERVAL 2 SECOND)"
);
CampaignAttemptService::markFinalized((int) db()->getLastInsertID(), 'BUSY', 17, '486', 'TEST');
check('one failure after a reactivation does not suspend the contact again', stateOf(61, 301) === 'ELIGIBLE', stateOf(61, 301));

addFailedAttempt(61, 301, 2, '573009990001', 'NOW() + INTERVAL 5 SECOND');
CampaignAnalyticsService::syncAllAnalyticsAndFailedCdr(0);
check('new failures after the reactivation suspend the contact again', stateOf(61, 301) === 'TEMP_SUSPENDED', stateOf(61, 301));

twoClientsSharingANumber();
CampaignRestrictionService::restrictContact(61, '573009990001', 'tester');
$restrictOwners = db()->createCommand("SELECT id_user FROM pkg_restrict_phone WHERE number = '573009990001'")->queryColumn();
check('restrict stores the number under the campaign owner', array_map('intval', $restrictOwners) === [2], implode(',', $restrictOwners));
check('restrict blocks the contact in its own campaign', stateOf(61, 301) === 'ADMIN_RESTRICTED' && numberStatus(301) === 4 && cacheOf(61) === 'ADMIN_RESTRICTED', stateOf(61, 301) . '/' . numberStatus(301) . '/' . cacheOf(61));
check('restrict does not touch the same number of another client', stateOf(62, 302) === 'TEMP_SUSPENDED' && numberStatus(302) === 2 && cacheOf(62) === 'TEMP_SUSPENDED', stateOf(62, 302) . '/' . numberStatus(302) . '/' . cacheOf(62));
run("UPDATE pkg_campaign_optimizer_state SET policy_status = 'ELIGIBLE' WHERE id_campaign = 62");
$own   = CampaignRestrictionService::checkEligibility(61, 301, 2, '573009990001');
$other = CampaignRestrictionService::checkEligibility(62, 302, 3, '573009990001');
check('the restricted number is not eligible for its owner', $own['eligible'] === false, json_encode($own));
check('the other client can still call the number', $other['eligible'] === true, json_encode($other));

// ---------------------------------------------------------------------------
// Caller ID hook: rotate only DYNAMIC campaigns, only among the owner's numbers
// ---------------------------------------------------------------------------
function callerIdsDialed($campaignCallerId, array $ownerCids)
{
    global $wide;
    resetData();
    run('DELETE FROM pkg_callerid');
    addRouting('99');
    clearSpool();
    addUser(2, 'otherClient');
    for ($i = 1; $i <= 30; $i++) {
        run("INSERT INTO pkg_callerid (cid, id_user, activated) VALUES (:cid, 2, 1)", [':cid' => '57999900' . sprintf('%02d', $i)]);
    }
    foreach ($ownerCids as $cid) {
        run("INSERT INTO pkg_callerid (cid, id_user, activated) VALUES (:cid, 1, 1)", [':cid' => $cid]);
    }
    addPhonebook(14, 1);
    addCampaign(70, 1, [14], array_merge($wide, allDays(), [
        'daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60, 'callerid' => $campaignCallerId,
    ]));
    addAudio(70);
    for ($i = 1; $i <= 6; $i++) {
        addNumber(400 + $i, 14, '57300555000' . $i, 1, 0);
    }
    runCommand('MassiveCall');

    $dialed = [];
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        if (preg_match('/^Callerid: (.*)$/m', file_get_contents($file), $m)) {
            $dialed[] = trim($m[1]);
        }
    }
    sort($dialed);
    return $dialed;
}

$dialed = callerIdsDialed('DYNAMIC', ['5711110001', '5711110002']);
check(
    'a DYNAMIC campaign rotates only among its owner\'s Caller IDs',
    count($dialed) === 6 && array_diff($dialed, ['5711110001', '5711110002']) === [],
    implode(',', $dialed)
);

$dialed = callerIdsDialed('5712345678', ['5711110001', '5711110002']);
check('a fixed Caller ID is dialed as configured', $dialed === array_fill(0, 6, '5712345678'), implode(',', $dialed));

$dialed = callerIdsDialed('DYNAMIC', []);
check(
    'a DYNAMIC campaign whose owner has no Caller IDs never borrows another client\'s number',
    count($dialed) === 6 && array_unique($dialed) === [''],
    implode(',', $dialed)
);

// ---------------------------------------------------------------------------
// Findings of the independent review
// ---------------------------------------------------------------------------

// A real LOAD DATA with quoted fields, a delimiter inside quotes and an unknown header with a space.
resetData();
addPhonebook(15, 1);
$csvFile = sys_get_temp_dir() . '/mbilling_test_import_' . getmypid() . '.csv';
file_put_contents(
    $csvFile,
    "number;name;city;Extra Info\n"
    . "\"573007770001\";\"Perez; Juan\";\"Bogota\";\"x\"\n"
    . "573007770002;Ana \"\"la jefa\"\";Cali;y\n"
);
chmod($csvFile, 0644);
$interpreter = new CSVInterpreter($csvFile, ';');
$recorder    = new CSVActiveRecorder($interpreter->toArray(), new PhoneNumber, [['key' => 'id_phonebook', 'value' => 15]]);
$recorder->save();
@unlink($csvFile);
$imported = db()->createCommand('SELECT number, name, city FROM pkg_phonenumber WHERE id_phonebook = 15 ORDER BY id')->queryAll();
check(
    'a CSV with quoted fields imports the values without the quotes',
    count($imported) === 2
        && $imported[0] === ['number' => '573007770001', 'name' => 'Perez; Juan', 'city' => 'Bogota']
        && $imported[1]['number'] === '573007770002' && $imported[1]['city'] === 'Cali',
    json_encode($imported) . ' ' . implode('|', $recorder->getErrors())
);

check('a filter with no field is not accepted as a reprocess filter', PhoneNumberController::reprocessScope([new stdClass]) === null);

// Restrict when the campaign uses a phonebook that belongs to another user.
resetData();
LoadConfig::getConfig();
addUser(2, 'clientA');
addPhonebook(31, 1); // owned by the admin, assigned to the client's campaign
addCampaign(63, 2, [31]);
addOptimizerConfig(63, 'OBSERVATION');
addNumber(501, 31, '573008880001', 1);
run("INSERT INTO pkg_restrict_phone (number, id_user, direction) VALUES ('573008880001', 2, 1)"); // the client's own rule for the same number, another direction
CampaignRestrictionService::restrictContact(63, '573008880001', 'tester');
check('restrict blocks the number in a phonebook assigned to the campaign but owned by another user', numberStatus(501) === 4, (string) numberStatus(501));
run("UPDATE pkg_campaign_optimizer_state SET policy_status = 'ELIGIBLE' WHERE id_campaign = 63");
$copy = CampaignRestrictionService::checkEligibility(63, 501, 2, '573008880001');
check('restrict still applies when the client already had the number with another direction', $copy['eligible'] === false && $copy['reason'] === 'GLOBAL_RESTRICT_PHONE', json_encode($copy));

// Reactivate reports how many contacts of the campaign carry the number.
CampaignRestrictionService::reactivateContact(63, '573008880001', 'tester');
check('reactivate counts a contact that was already active', CampaignRestrictionService::reactivateContact(63, '573008880001', 'tester') === 1);
check('reactivate reports that no contact of the campaign has the number', CampaignRestrictionService::reactivateContact(63, '99573008880001', 'tester') === 0);

// A restriction saved before the fix, with the trunk prefix, keeps blocking the contact.
resetData();
addRouting('99');
clearSpool();
addPhonebook(16, 1);
addCampaign(64, 1, [16], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(64);
addOptimizerConfig(64, 'ACTIVE');
addNumber(601, 16, '573006660001', 1, 0);
addNumber(602, 16, '573006660002', 1, 0);
run("INSERT INTO pkg_restrict_phone (number, id_user, direction) VALUES ('99573006660001', 1, 3)");
runCommand('MassiveCall');
$channels = [];
foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
    if (preg_match('/^Channel: (.*)$/m', file_get_contents($file), $m)) {
        $channels[] = trim($m[1]);
    }
}
check('a restriction stored with the trunk prefix still stops the call', $channels === ['PJSIP/99573006660002@trunk5'], implode(',', $channels));

// Results are matched only against calls of the campaign owner.
function dispatchedAttempt($idOwner)
{
    resetData();
    run('DELETE FROM pkg_cdr');
    addUser(2, 'clientA');
    addUser(3, 'clientB');
    addPhonebook(21, 2);
    addCampaign(65, 2, [21]);
    addNumber(701, 21, '573004440001', 2);
    run(
        "INSERT INTO pkg_campaign_optimizer_attempt (attempt_uuid, id_campaign, id_phonenumber, id_user_owner, original_number, canonical_number, status, reserved_at, dispatched_at)
         VALUES (UUID(), 65, 701, 2, '573004440001', '573004440001', 'DISPATCHED', NOW() - INTERVAL 30 SECOND, NOW() - INTERVAL 30 SECOND)"
    );
    run(
        "INSERT INTO pkg_cdr (id_user, uniqueid, calledstation, src, starttime, sessiontime, real_sessiontime) VALUES (:u, '1700000000.1', '573004440001', 'x', NOW() - INTERVAL 20 SECOND, 30, 30)",
        [':u' => $idOwner]
    );
    CampaignResultAdapter::reconcileDispatchedAttempts();
    return (string) scalar('SELECT status FROM pkg_campaign_optimizer_attempt WHERE id_campaign = 65');
}
$status = dispatchedAttempt(3);
check('a call of another client to the same number does not mark the attempt as answered', $status === 'DISPATCHED', $status);
$status = dispatchedAttempt(2);
check('the owner\'s own answered call marks the attempt as answered', $status === 'ANSWERED', $status);

// ---------------------------------------------------------------------------
// OBSERVATION mode must not change how a campaign dials
// ---------------------------------------------------------------------------
function campaignDialSettings($idCampaign)
{
    return db()->createCommand('SELECT daily_start_time, daily_stop_time, frequency, max_frequency, audio FROM pkg_campaign WHERE id = :id')
        ->bindValue(':id', $idCampaign)->queryRow();
}

function optimizerCampaign($mode, $audioDir)
{
    resetData();
    addPhonebook(17, 1);
    addCampaign(80, 1, [17], ['daily_start_time' => '10:11:00', 'daily_stop_time' => '12:13:00', 'frequency' => 7, 'max_frequency' => 9, 'audio' => 'original.wav']);
    addOptimizerConfig(80, $mode, [
        'timezone' => 'America/Bogota', 'weekday_frequency' => 80, 'weekday_max_frequency' => 100, 'weekend_frequency' => 20, 'weekend_max_frequency' => 50,
        'enable_audio_rotation' => 1, 'audio_rotation_interval_min' => 15, 'audio_source_path' => $audioDir,
    ]);
}

$audioDir = sys_get_temp_dir() . '/mbilling_test_audio_' . getmypid();
@mkdir($audioDir, 0777, true);
file_put_contents($audioDir . '/promo.wav', 'RIFF-test-audio');
$soundsDir = '/usr/local/src/magnus/sounds/';
@mkdir($soundsDir, 0777, true);
@unlink($soundsDir . 'idCampaign_80.wav');
@unlink($soundsDir . 'idCampaign_80.gsm');
$original = ['daily_start_time' => '10:11:00', 'daily_stop_time' => '12:13:00', 'frequency' => '7', 'max_frequency' => '9', 'audio' => 'original.wav'];

optimizerCampaign('OBSERVATION', $audioDir);
$schedule = CampaignScheduleService::calculateScheduleForDay(80);
$rotation = CampaignAudioService::rotateCampaignAudio(80, $soundsDir, true);
LoadConfig::getConfig();
check('OBSERVATION keeps the campaign schedule, frequency and audio', campaignDialSettings(80) == $original, json_encode(campaignDialSettings(80)));
check('OBSERVATION still records the schedule it would apply', is_array($schedule) && (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_schedule WHERE id_campaign = 80') === 1);
check('OBSERVATION campaigns are not reported as schedules applied', CampaignScheduleService::syncAllActiveCampaignSchedules() === 0);
LoadConfig::getConfig();
check('OBSERVATION does not replace the campaign audio file', empty($rotation['rotated']) && ! file_exists($soundsDir . 'idCampaign_80.wav'), json_encode($rotation));

@unlink($soundsDir . 'idCampaign_80.wav');
optimizerCampaign('ACTIVE', $audioDir);
CampaignScheduleService::calculateScheduleForDay(80);
$rotation = CampaignAudioService::rotateCampaignAudio(80, $soundsDir, true);
LoadConfig::getConfig();
$applied = campaignDialSettings(80);
check('ACTIVE applies the optimizer schedule and frequency', $applied['daily_start_time'] !== '10:11:00' && in_array((int) $applied['frequency'], [80, 20], true), json_encode($applied));
check('ACTIVE rotates the campaign audio', ! empty($rotation['rotated']) && file_exists($soundsDir . 'idCampaign_80.wav'), json_encode($rotation));
@unlink($soundsDir . 'idCampaign_80.wav');
@unlink($audioDir . '/promo.wav');
@rmdir($audioDir);

// ---------------------------------------------------------------------------
// A number rejected by the daily limit is not counted as a try
// ---------------------------------------------------------------------------
resetData();
addRouting('99');
clearSpool();
addPhonebook(18, 1);
addCampaign(81, 1, [18], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(81);
addOptimizerConfig(81, 'ACTIVE', ['max_daily_attempts' => 2]);
addNumber(801, 18, '573002220001', 1, 0);
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573002220001', CURDATE(), 0, 2)");
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573002220001', CURDATE() + INTERVAL 1 DAY, 0, 2)");
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573002220001', CURDATE() - INTERVAL 1 DAY, 0, 2)");
runCommand('MassiveCall');
$rejected = db()->createCommand('SELECT status, try FROM pkg_phonenumber WHERE id = 801')->queryRow();
check('a number rejected by the daily limit queues no call', count(glob('/var/spool/asterisk/outgoing/*.call') ?: []) === 0);
check('a number rejected by the daily limit is not counted as a try', (int) $rejected['try'] === 0, json_encode($rejected));
check('a number rejected by the daily limit waits as pending for the next reprocess', (int) $rejected['status'] === 2, json_encode($rejected));

// ---------------------------------------------------------------------------
// The daily limit holds when two dialers pass the eligibility check at once
// ---------------------------------------------------------------------------
function reserveWhenQuotaIsLost($mode)
{
    resetData();
    addPhonebook(19, 1);
    addCampaign(82, 1, [19]);
    addOptimizerConfig(82, $mode);
    addNumber(901, 19, '573002220009', 1, 0);
    // The other dialer is simulated: eligibility says yes, the atomic reservation says the quota is gone.
    $child = sys_get_temp_dir() . '/mbilling_test_race_' . getmypid() . '.php';
    file_put_contents($child, '<?php
        class CampaignRestrictionService {
            public static function checkEligibility() { return ["eligible" => true, "reason" => null, "mode" => "' . $mode . '"]; }
            public static function reserveQuota() { return false; }
        }
        require_once ' . var_export(dirname(__DIR__) . '/yii/framework/yii.php', true) . ';
        Yii::createConsoleApplication(' . var_export(dirname(__DIR__) . '/protected/config/cron.php', true) . ');
        $attempt = CampaignAttemptService::reserveAttempt(82, 901, 1, "573002220009");
        echo $attempt ? "RESERVED" : "REJECTED";
    ');
    $out = trim((string) shell_exec('php ' . escapeshellarg($child) . ' 2>&1'));
    @unlink($child);
    return $out;
}
$out = reserveWhenQuotaIsLost('ACTIVE');
check('ACTIVE rejects the call when the quota reservation is refused', $out === 'REJECTED' && (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_attempt') === 0, $out);
$out = reserveWhenQuotaIsLost('OBSERVATION');
check('OBSERVATION still lets the call through and flags it', $out === 'RESERVED' && strpos((string) scalar('SELECT evidence_source FROM pkg_campaign_optimizer_attempt'), 'OBSERVATION_FLAG') === 0, $out);

// ---------------------------------------------------------------------------
// Reservations: the atomic limit, and what happens to the ones left behind
// ---------------------------------------------------------------------------
resetData();
LoadConfig::getConfig();
$today = date('Y-m-d');
check('the first reservation for a number is accepted', CampaignRestrictionService::reserveQuota(1, '573002240001', $today, 2) === true);
check('a reservation up to the limit is accepted', CampaignRestrictionService::reserveQuota(1, '573002240001', $today, 2) === true);
check('a reservation past the limit is refused', CampaignRestrictionService::reserveQuota(1, '573002240001', $today, 2) === false);

function reservedCount($number)
{
    return (int) scalar('SELECT SUM(reserved_count) FROM pkg_campaign_optimizer_daily WHERE canonical_number = :n', [':n' => $number]);
}

// An attempt that cannot be saved gives its quota back.
resetData();
LoadConfig::getConfig();
addPhonebook(19, 1);
addCampaign(83, 1, [19]);
addNumber(911, 19, '573002230001', 2);
$unsaved = CampaignAttemptService::reserveAttempt(83, 911, 1, '573002230001' . str_repeat('-', 25));
check('an attempt that cannot be saved gives its quota back', $unsaved === null && reservedCount('573002230001') === 0, 'reserved=' . reservedCount('573002230001'));

// A reservation left behind by a dialer that died, one still fresh, and one from a campaign
// whose local day is not the day of this session.
function oppositeDayZone($unixTime)
{
    $here = date('Y-m-d', $unixTime);
    foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
        $there = (new DateTime('@' . $unixTime))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
        if ($there !== $here) {
            return [$zone, $there];
        }
    }
    return [null, $here];
}
resetData();
LoadConfig::getConfig();
addPhonebook(19, 1);
addCampaign(83, 1, [19]);
addCampaign(84, 1, [19]);
addNumber(912, 19, '573002230002', 2);
addNumber(913, 19, '573002230003', 2);
addNumber(914, 19, '573002230004', 2);
$reservedAt             = time() - 1800;
list($farZone, $farDay) = oppositeDayZone($reservedAt);
addOptimizerConfig(84, 'ACTIVE', ['timezone' => $farZone]);
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES
     (1, '573002230002', :d1, 1, 0), (1, '573002230003', :d2, 1, 0), (1, '573002230004', :d3, 1, 0)",
    [':d1' => date('Y-m-d', $reservedAt), ':d2' => date('Y-m-d'), ':d3' => $farDay]);
run("INSERT INTO pkg_campaign_optimizer_attempt (attempt_uuid, id_campaign, id_phonenumber, id_user_owner, original_number, canonical_number, status, reserved_at) VALUES
     (UUID(), 83, 912, 1, '573002230002', '573002230002', 'RESERVED', FROM_UNIXTIME(:t1)),
     (UUID(), 83, 913, 1, '573002230003', '573002230003', 'RESERVED', NOW() - INTERVAL 20 SECOND),
     (UUID(), 84, 914, 1, '573002230004', '573002230004', 'RESERVED', FROM_UNIXTIME(:t2))",
    [':t1' => $reservedAt, ':t2' => $reservedAt]);
CampaignAnalyticsService::syncAllAnalyticsAndFailedCdr(0);
LoadConfig::getConfig();
$attemptStatus = function ($idPhonenumber) {
    return (string) scalar('SELECT status FROM pkg_campaign_optimizer_attempt WHERE id_phonenumber = :p', [':p' => $idPhonenumber]);
};
check('a reservation left by a dead dialer is closed and frees its quota', $attemptStatus(912) === 'UNKNOWN' && reservedCount('573002230002') === 0, $attemptStatus(912) . '/' . reservedCount('573002230002'));
check('a fresh reservation is left alone', $attemptStatus(913) === 'RESERVED' && reservedCount('573002230003') === 1, $attemptStatus(913) . '/' . reservedCount('573002230003'));
check("a stale reservation of a campaign in $farZone frees the quota of its own local day", $attemptStatus(914) === 'UNKNOWN' && reservedCount('573002230004') === 0, $attemptStatus(914) . '/' . reservedCount('573002230004'));
check('a closed stale reservation does not count as a failed call', (int) scalar("SELECT COUNT(*) FROM pkg_campaign_failed_analytics WHERE canonical_number = '573002230002'") === 0);

// A cancelled attempt frees its quota once, even with a long error message.
resetData();
LoadConfig::getConfig();
addPhonebook(19, 1);
addCampaign(83, 1, [19]);
addNumber(915, 19, '573002230005', 2);
run("INSERT INTO pkg_campaign_optimizer_daily (id_user_owner, canonical_number, local_date, reserved_count, initiated_count) VALUES (1, '573002230005', :d, 2, 0)", [':d' => date('Y-m-d', time() - 1800)]);
run("INSERT INTO pkg_campaign_optimizer_attempt (attempt_uuid, id_campaign, id_phonenumber, id_user_owner, original_number, canonical_number, status, reserved_at) VALUES
     (UUID(), 83, 915, 1, '573002230005', '573002230005', 'RESERVED', FROM_UNIXTIME(:t)),
     (UUID(), 83, 915, 1, '573002230005', '573002230005', 'DISPATCHED', FROM_UNIXTIME(:t2))", [':t' => time() - 1800, ':t2' => time() - 1800]);
$cancelId = (int) scalar("SELECT id FROM pkg_campaign_optimizer_attempt WHERE status = 'RESERVED'");
CampaignAttemptService::markCancelled($cancelId, 'Unable to create Asterisk call-file staging directory');
CampaignAttemptService::expireStaleReservations();
check(
    'a cancelled attempt frees its quota exactly once',
    (string) scalar('SELECT status FROM pkg_campaign_optimizer_attempt WHERE id = :id', [':id' => $cancelId]) === 'CANCEL' && reservedCount('573002230005') === 1,
    scalar('SELECT status FROM pkg_campaign_optimizer_attempt WHERE id = :id', [':id' => $cancelId]) . '/' . reservedCount('573002230005')
);

// ---------------------------------------------------------------------------
// MassiveCall: one minute of calls fits in one minute
// ---------------------------------------------------------------------------
/** Queues $numbers calls at $frequency per minute and returns [seconds until the last one leaves, most calls in one second, files]. */
function paceOf($frequency, $numbers)
{
    global $wide;
    resetData();
    addRouting('99');
    clearSpool();
    addPhonebook(21, 1);
    addCampaign(90, 1, [21], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => $frequency]));
    addAudio(90);
    for ($i = 1; $i <= $numbers; $i++) {
        addNumber(7000 + $i, 21, '5730077' . sprintf('%05d', $i), 1, 0);
    }
    $started = time();
    runCommand('MassiveCall');
    clearstatcache();
    $perSecond = [];
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        $second             = filemtime($file) - $started;
        $perSecond[$second] = ($perSecond[$second] ?? 0) + 1;
    }

    return [$perSecond ? max(array_keys($perSecond)) : -1, $perSecond ? max($perSecond) : 0, array_sum($perSecond)];
}

foreach ([45 => 1, 100 => 2, 150 => 3, 240 => 4] as $frequency => $mostPerSecond) {
    list($lastSecond, $busiest, $files) = paceOf($frequency, $frequency);
    check(
        "at $frequency calls per minute the whole batch leaves within the minute, evenly",
        $files === $frequency && $lastSecond <= 62 && $lastSecond >= 55 && $busiest <= $mostPerSecond,
        "files=$files last=+{$lastSecond}s busiest second=$busiest"
    );
}

// ---------------------------------------------------------------------------
// MassiveCall: each number goes out through the trunk of its own route
// ---------------------------------------------------------------------------
function channelsQueued()
{
    $channels = [];
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        if (preg_match('/^Channel: (.*)$/m', file_get_contents($file), $m)) {
            $channels[] = trim($m[1]);
        }
    }
    sort($channels);
    return $channels;
}

resetData();
addRouting('99');
clearSpool();
// A second destination (52...) whose only trunk is switched off.
run("INSERT INTO pkg_prefix (id, prefix, destination) VALUES (6, '52', 'Mexico')");
run("INSERT INTO pkg_trunk (id, id_provider, trunkcode, trunkprefix, removeprefix, host, fromdomain, providertech, providerip, user, secret, allow, link_sms, sms_res, language, status)
     VALUES (6, 5, 'trunk6', '88', '', 'h', '', 'PJSIP', 'h', '', '', 'g729', '', '', '', 0)");
run("INSERT INTO pkg_trunk_group (id, name, type) VALUES (6, 'group6', 1)");
run("INSERT INTO pkg_trunk_group_trunk (id_trunk_group, id_trunk) VALUES (6, 6)");
run("INSERT INTO pkg_rate (id_plan, id_trunk_group, id_prefix, status) VALUES (5, 6, 6, 1)");
addPhonebook(22, 1);
addCampaign(91, 1, [22], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(91);
addNumber(7101, 22, '573007710001', 1, 0);
addNumber(7102, 22, '523007710002', 1, 0);
runCommand('MassiveCall');
check('a number whose route has no active trunk does not leave through the trunk of the previous number', channelsQueued() === ['PJSIP/99573007710001@trunk5'], implode(',', channelsQueued()));

// A number can be active with one try already counted (a failed WhatsApp send leaves it so).
// It gets its second try on its own route instead of on whatever trunk the previous number used.
resetData();
addRouting('99');
clearSpool();
addPhonebook(22, 1);
addCampaign(91, 1, [22], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(91);
addNumber(7103, 22, '573007710003', 1, 1);
addNumber(7104, 22, '573007710004', 1, 2);
runCommand('MassiveCall');
check('a number on its second try is dialed through its own trunk', channelsQueued() === ['PJSIP/99573007710003@trunk5'], implode(',', channelsQueued()));
check('a number already tried twice is switched off, as before', numberStatus(7104) === 0, (string) numberStatus(7104));

// A trunk group of a type the dialer has no rule for ("Weight") uses its trunks in order,
// whether its number is the first of the pass or comes after a number of another route.
function weightedRoute($trunkStatus)
{
    run("INSERT INTO pkg_prefix (id, prefix, destination) VALUES (6, '52', 'Mexico')");
    run("INSERT INTO pkg_trunk (id, id_provider, trunkcode, trunkprefix, removeprefix, host, fromdomain, providertech, providerip, user, secret, allow, link_sms, sms_res, language, status)
         VALUES (6, 5, 'trunk6', '88', '', 'h', '', 'PJSIP', 'h', '', '', 'g729', '', '', '', :s)", [':s' => $trunkStatus]);
    run("INSERT INTO pkg_trunk_group (id, name, type) VALUES (6, 'group6', 4)");
    run("INSERT INTO pkg_trunk_group_trunk (id_trunk_group, id_trunk) VALUES (6, 6)");
    run("INSERT INTO pkg_rate (id_plan, id_trunk_group, id_prefix, status) VALUES (5, 6, 6, 1)");
}

function trunkIdsQueued()
{
    $ids = [];
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        if (preg_match('/^Set:TRUNK_ID=(\d+)$/m', file_get_contents($file), $m)) {
            $ids[] = (int) $m[1];
        }
    }
    sort($ids);
    return $ids;
}

foreach (['first' => [7105 => '523007710005', 7106 => '573007710006'], 'second' => [7105 => '573007710005', 7106 => '523007710006']] as $position => $numbers) {
    resetData();
    addRouting('99');
    weightedRoute(1);
    clearSpool();
    addPhonebook(22, 1);
    addCampaign(91, 1, [22], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
    addAudio(91);
    foreach ($numbers as $id => $number) {
        addNumber($id, 22, $number, 1, 0);
    }
    list($code, $output) = runCommand('MassiveCall');
    $expected            = ['PJSIP/8852300771000' . ($position === 'first' ? '5' : '6') . '@trunk6', 'PJSIP/9957300771000' . ($position === 'first' ? '6' : '5') . '@trunk5'];
    check(
        "a number of a weighted trunk group dialed $position leaves through its own trunk",
        channelsQueued() === $expected && trunkIdsQueued() === [5, 6],
        implode(',', channelsQueued()) . ' trunks=' . implode(',', trunkIdsQueued()) . ' output=[' . substr($output, 0, 160) . ']'
    );
}

// A group that picks the cheapest trunk (type 3) still dials.
resetData();
addRouting('99');
run('UPDATE pkg_trunk_group SET type = 3');
clearSpool();
addPhonebook(22, 1);
addCampaign(91, 1, [22], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(91);
addNumber(7109, 22, '573007710009', 1, 0);
list($code, $output) = runCommand('MassiveCall');
check('a number of a lowest-cost trunk group is dialed', channelsQueued() === ['PJSIP/99573007710009@trunk5'], implode(',', channelsQueued()) . " output=[$output]");

// Numbers that cannot leave because their route has no active trunk are reported, not lost in silence.
resetData();
addRouting('99');
run('UPDATE pkg_trunk SET status = 0');
clearSpool();
addPhonebook(22, 1);
addCampaign(91, 1, [22], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(91);
addNumber(7107, 22, '573007710007', 1, 0);
addNumber(7108, 22, '573007710008', 1, 0);
$cronLog = Yii::app()->getRuntimePath() . '/cron.log';
$logSize = file_exists($cronLog) ? filesize($cronLog) : 0;
list($code, $output) = runCommand('MassiveCall');
clearstatcache();
$newLog = file_exists($cronLog) ? (string) file_get_contents($cronLog, false, null, $logSize) : '';
check('numbers left without an active trunk are counted in the pass summary and in the log', strpos($output, '2 without an active trunk') !== false && strpos($newLog, '2 number(s) had no active trunk') !== false, "output=[$output] log=[" . substr($newLog, 0, 200) . ']');

// ---------------------------------------------------------------------------
// MassiveCall: the order in which numbers are picked
// ---------------------------------------------------------------------------
resetData();
addRouting('99');
clearSpool();
addPhonebook(31, 1);
addPhonebook(32, 1);
addCampaign(93, 1, [31, 32], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 3]));
addAudio(93);
addNumber(9001, 32, '573009900001', 1, 0);
addNumber(9002, 31, '573009900002', 1, 0);
addNumber(9003, 31, '573009900003', 1, 0);
addNumber(9004, 31, '573009900004', 1, 0);
addNumber(9005, 31, '573009900005', 1, 0);
run('UPDATE pkg_phonenumber SET creationdate = NOW() - INTERVAL 3 DAY WHERE id = 9004');
runCommand('MassiveCall');
$picked = array_map('intval', db()->createCommand('SELECT id FROM pkg_phonenumber WHERE status = 2 ORDER BY id')->queryColumn());
check('numbers are picked phonebook by phonebook, the oldest first, then by id', $picked === [9002, 9003, 9004], implode(',', $picked));

// Two DYNAMIC campaigns of different owners in the same pass: each one rotates among its own Caller IDs.
resetData();
run('DELETE FROM pkg_callerid');
addRouting('99');
clearSpool();
addUser(2, 'otherClient');
run('UPDATE pkg_user SET id_plan = 5, credit = 100 WHERE id = 2');
foreach ([1 => ['5711110001', '5711110002'], 2 => ['5722220001', '5722220002']] as $owner => $cids) {
    foreach ($cids as $cid) {
        run("INSERT INTO pkg_callerid (cid, id_user, activated) VALUES (:cid, :u, 1)", [':cid' => $cid, ':u' => $owner]);
    }
    addPhonebook(40 + $owner, $owner);
    addCampaign(94 + $owner, $owner, [40 + $owner], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60, 'callerid' => 'DYNAMIC']));
    addAudio(94 + $owner);
    for ($i = 1; $i <= 8; $i++) {
        addNumber(9100 + $owner * 10 + $i, 40 + $owner, '57300910' . $owner . '00' . $i, 1, 0);
    }
}
runCommand('MassiveCall');
$mixed = [];
$seen  = 0;
foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
    $text = file_get_contents($file);
    if (preg_match('/^Callerid: (.*)$/m', $text, $cid) && preg_match('/^Set:IDUSER=(\d+)$/m', $text, $owner)) {
        $seen++;
        if (strpos(trim($cid[1]), $owner[1] === '1' ? '57111' : '57222') !== 0) {
            $mixed[] = $owner[1] . ':' . trim($cid[1]);
        }
    }
}
check('two DYNAMIC campaigns in one pass never use the Caller IDs of the other owner', $seen === 16 && $mixed === [], "calls=$seen mixed=" . implode(',', $mixed));

// ---------------------------------------------------------------------------
// MassiveCall: numbers the optimizer rejects do not use up the calls of the minute
// ---------------------------------------------------------------------------
function numbersDialed()
{
    $numbers = [];
    foreach (glob('/var/spool/asterisk/outgoing/*.call') ?: [] as $file) {
        if (preg_match('/^Set:CALLED=(\d+)$/m', file_get_contents($file), $m)) {
            $numbers[] = $m[1];
        }
    }
    sort($numbers);
    return $numbers;
}

function setState($idCampaign, $idPhonenumber, $status, $expiresSql = 'NULL')
{
    run(
        "INSERT INTO pkg_campaign_optimizer_state (id_campaign, id_phonenumber, policy_status, suspension_expires_at) VALUES (:c, :p, :s, $expiresSql)",
        [':c' => $idCampaign, ':p' => $idPhonenumber, ':s' => $status]
    );
}

resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 5]));
addAudio(96);
addOptimizerConfig(96, 'ACTIVE', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 10; $i++) {
    addNumber(9200 + $i, 24, '5730092000' . sprintf('%02d', $i), 1, 0);
}
setState(96, 9201, 'TEMP_SUSPENDED', 'NOW() + INTERVAL 1 DAY');
setState(96, 9202, 'ADMIN_RESTRICTED');
setState(96, 9203, 'TEMP_SUSPENDED', 'NOW() + INTERVAL 1 DAY');
setState(96, 9204, 'TEMP_SUSPENDED', 'NOW() - INTERVAL 1 HOUR'); // already over: the number is called
list($code, $output) = runCommand('MassiveCall');
check(
    'the calls of the minute are completed with other numbers when the optimizer rejects some',
    numbersDialed() === ['573009200004', '573009200005', '573009200006', '573009200007', '573009200008'],
    implode(',', numbersDialed()) . " output=[$output]"
);
$rejectedRows = db()->createCommand('SELECT status, try FROM pkg_phonenumber WHERE id IN (9201, 9202, 9203) ORDER BY id')->queryAll();
check(
    'the rejected numbers wait as pending without a try counted, as before',
    array_map(function ($r) { return $r['status'] . '/' . $r['try']; }, $rejectedRows) === ['2/0', '2/0', '2/0'],
    json_encode($rejectedRows)
);
check('numbers beyond the calls of the minute stay active', numberStatus(9209) === 1 && numberStatus(9210) === 1, numberStatus(9209) . '/' . numberStatus(9210));
check('a suspension that is over is lifted when the number is called', stateOf(96, 9204) === 'ELIGIBLE', (string) stateOf(96, 9204));

// A list where the optimizer rejects everything is not walked without end in one pass.
resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 5]));
addAudio(96);
addOptimizerConfig(96, 'ACTIVE', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 40; $i++) {
    addNumber(9300 + $i, 24, '5730093000' . sprintf('%02d', $i), 1, 0);
    setState(96, 9300 + $i, 'ADMIN_RESTRICTED');
}
runCommand('MassiveCall');
$walked = (int) scalar('SELECT COUNT(*) FROM pkg_phonenumber WHERE status = 2');
check('a pass looks for replacements a limited number of times', numbersDialed() === [] && $walked > 5 && $walked <= 20, "calls=" . count(numbersDialed()) . " walked=$walked");

// Without the optimizer enforcing, nothing is rejected and the pass takes exactly its frequency.
resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 5]));
addAudio(96);
addOptimizerConfig(96, 'OBSERVATION', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 10; $i++) {
    addNumber(9400 + $i, 24, '5730094000' . sprintf('%02d', $i), 1, 0);
}
setState(96, 9401, 'ADMIN_RESTRICTED');
runCommand('MassiveCall');
check('OBSERVATION still dials what it would have rejected and takes no extra numbers', count(numbersDialed()) === 5 && (int) scalar('SELECT COUNT(*) FROM pkg_phonenumber WHERE status = 2') === 5, implode(',', numbersDialed()));

// The same number twice in one batch: the daily limit still counts both.
resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(96);
addOptimizerConfig(96, 'ACTIVE', ['enable_audio_rotation' => 0, 'max_daily_attempts' => 1]);
addNumber(9501, 24, '573009500001', 1, 0);
addNumber(9502, 24, '573009500001', 1, 0);
addNumber(9503, 24, '573009500003', 1, 0);
runCommand('MassiveCall');
check('a number repeated in the same batch is called once when the daily limit is one', numbersDialed() === ['573009500001', '573009500003'], implode(',', numbersDialed()));

// Things that change while a pass is running. A trigger stands in for the other process: it acts
// when the pass records its first call.
function duringThePass($sql)
{
    run('DROP TRIGGER IF EXISTS test_during_pass');
    run("CREATE TRIGGER test_during_pass AFTER INSERT ON pkg_campaign_optimizer_attempt FOR EACH ROW
         BEGIN
             IF (SELECT COUNT(*) FROM pkg_campaign_optimizer_attempt) = 1 THEN
                 $sql;
             END IF;
         END");
}

// The reprocess makes the pending numbers active again while the pass is dialing them.
resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 4]));
addAudio(96);
addOptimizerConfig(96, 'ACTIVE', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 4; $i++) {
    addNumber(9800 + $i, 24, '57300980000' . $i, 1, 0);
}
setState(96, 9801, 'ADMIN_RESTRICTED');
duringThePass('UPDATE pkg_phonenumber SET status = 1, try = 0 WHERE status = 2');
runCommand('MassiveCall');
run('DROP TRIGGER IF EXISTS test_during_pass');
check('a number made active again during the pass is not called a second time in it', numbersDialed() === ['573009800002', '573009800003', '573009800004'], implode(',', numbersDialed()));

// A contact is restricted, and another suspended, while the pass is dialing its round.
resetData();
addRouting('99');
clearSpool();
addPhonebook(24, 1);
addCampaign(96, 1, [24], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(96);
addOptimizerConfig(96, 'ACTIVE', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 5; $i++) {
    addNumber(9900 + $i, 24, '57300990000' . $i, 1, 0);
}
duringThePass("INSERT INTO pkg_campaign_optimizer_state (id_campaign, id_phonenumber, policy_status, suspension_expires_at)
               VALUES (96, 9903, 'ADMIN_RESTRICTED', NULL), (96, 9904, 'TEMP_SUSPENDED', NOW() + INTERVAL 1 DAY)");
runCommand('MassiveCall');
run('DROP TRIGGER IF EXISTS test_during_pass');
check('a contact restricted or suspended while the pass runs is not called by it', numbersDialed() === ['573009900001', '573009900002', '573009900005'], implode(',', numbersDialed()));

// ---------------------------------------------------------------------------
// MassiveCall: blocked numbers are looked up through the index, with the same rules
// ---------------------------------------------------------------------------
function rowsRead()
{
    // Rows the server walked through, by index or by table scan. Nothing else uses the test server.
    $total = 0;
    foreach (db()->createCommand("SHOW GLOBAL STATUS WHERE Variable_name IN ('Handler_read_next', 'Handler_read_rnd_next')")->queryAll() as $row) {
        $total += (int) $row['Value'];
    }
    return $total;
}

resetData();
addRouting('99');
clearSpool();
addUser(2, 'otherClient');
addPhonebook(25, 1);
addCampaign(97, 1, [25], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(97);
addOptimizerConfig(97, 'ACTIVE', ['enable_audio_rotation' => 0]);
for ($i = 1; $i <= 30; $i++) {
    addNumber(9600 + $i, 25, '5730096000' . sprintf('%02d', $i), 1, 0);
}
run("INSERT INTO pkg_restrict_phone (id_user, number, direction) SELECT 1, CONCAT('5731', LPAD(seq, 8, '0')), 2 FROM seq_1_to_30000");
run("INSERT INTO pkg_restrict_phone (id_user, number, direction) VALUES
     (1, '57300960000', 2),      -- a prefix: stops 573009600001 to 573009600009
     (1, '573009600014', 3),     -- the exact number
     (1, '99573009600013', 3),   -- stored with the trunk prefix, as older versions did
     (2, '573009600011', 3),     -- another client's rule: does not apply
     (1, '573009600012', 1),     -- inbound only: does not apply
     (1, '5730096000155', 2)     -- longer than the number: does not apply");
$readBefore = rowsRead();
runCommand('MassiveCall');
$read     = rowsRead() - $readBefore;
$expected = [];
foreach ([10, 11, 12, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 30] as $i) {
    $expected[] = '5730096000' . $i;
}
check('blocked numbers are stopped by prefix, exact number and trunk-prefixed rule, and only by rules that apply', numbersDialed() === $expected, implode(',', numbersDialed()));
check('looking up blocked numbers does not read the whole block list for every number', $read < 30000, "rows read=$read");
run('DELETE FROM pkg_restrict_phone');

// A random trunk group keeps spreading the calls over its trunks.
resetData();
addRouting('99');
run("INSERT INTO pkg_trunk (id, id_provider, trunkcode, trunkprefix, removeprefix, host, fromdomain, providertech, providerip, user, secret, allow, link_sms, sms_res, language, status)
     VALUES (7, 5, 'trunk7', '77', '', 'h', '', 'PJSIP', 'h', '', '', 'g729', '', '', '', 1)");
run('INSERT INTO pkg_trunk_group_trunk (id_trunk_group, id_trunk) VALUES (5, 7)');
run('UPDATE pkg_trunk_group SET type = 2 WHERE id = 5');
clearSpool();
addPhonebook(25, 1);
addCampaign(97, 1, [25], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 60]));
addAudio(97);
for ($i = 1; $i <= 40; $i++) {
    addNumber(9700 + $i, 25, '5730097000' . sprintf('%02d', $i), 1, 0);
}
runCommand('MassiveCall');
$byTrunk = array_count_values(trunkIdsQueued());
check('a random trunk group still uses all its trunks within one pass', count(trunkIdsQueued()) === 40 && ($byTrunk[5] ?? 0) >= 5 && ($byTrunk[7] ?? 0) >= 5, json_encode($byTrunk));

// ---------------------------------------------------------------------------
// MassiveCall: database work per dialed number
// ---------------------------------------------------------------------------
function statements()
{
    return (int) db()->createCommand("SHOW GLOBAL STATUS LIKE 'Questions'")->queryRow()['Value'];
}

/** Statements a pass sends to the database for $numbers numbers. Nothing else uses the test server. */
function statementsOfPass($numbers, $callerid, $mode)
{
    global $wide;
    resetData();
    run('DELETE FROM pkg_callerid');
    addRouting('99');
    clearSpool();
    for ($i = 1; $i <= 40; $i++) {
        run("INSERT INTO pkg_callerid (cid, id_user, activated) VALUES (:cid, 1, 1)", [':cid' => '5711100' . sprintf('%03d', $i)]);
    }
    addPhonebook(23, 1);
    addCampaign(92, 1, [23], array_merge($wide, allDays(), ['daily_start_time' => '00:00:00', 'daily_stop_time' => '23:59:59', 'frequency' => 600, 'callerid' => $callerid]));
    if ($mode !== null) {
        addOptimizerConfig(92, $mode, ['enable_audio_rotation' => 0]);
    }
    addAudio(92);
    for ($i = 1; $i <= $numbers; $i++) {
        addNumber(8000 + $i, 23, '5730088' . sprintf('%05d', $i), 1, 0);
    }
    $before = statements();
    runCommand('MassiveCall');
    $used = statements() - $before;

    return [$used, count(glob('/var/spool/asterisk/outgoing/*.call') ?: [])];
}

foreach ([['without optimizer', '5712345678', null, 5], ['in OBSERVATION', '5712345678', 'OBSERVATION', 7], ['in ACTIVE with a DYNAMIC Caller ID', 'DYNAMIC', 'ACTIVE', 7]] as $case) {
    list($small, $smallFiles) = statementsOfPass(20, $case[1], $case[2]);
    list($large, $largeFiles) = statementsOfPass(120, $case[1], $case[2]);
    $perNumber                = ($large - $small) / 100;
    check(
        "a campaign {$case[0]} costs at most {$case[3]} statements per dialed number",
        $smallFiles === 20 && $largeFiles === 120 && $perNumber <= $case[3],
        "calls=$smallFiles/$largeFiles statements per number=$perNumber"
    );
}

// ---------------------------------------------------------------------------
// MassiveCall: a minute that is skipped or runs long is written to the log
// ---------------------------------------------------------------------------
$cronLog  = Yii::app()->getRuntimePath() . '/cron.log';
$logSize  = file_exists($cronLog) ? filesize($cronLog) : 0;
$heldLock = fopen(sys_get_temp_dir() . '/magnusbilling-campaign-dispatch.lock', 'c');
flock($heldLock, LOCK_EX);
list($code, $output) = runCommand('MassiveCall');
flock($heldLock, LOCK_UN);
fclose($heldLock);
clearstatcache();
$newLog = file_exists($cronLog) ? (string) file_get_contents($cronLog, false, null, $logSize) : '';
check('a scheduled pass that finds the previous one still running is logged', $code === 1 && stripos($newLog, 'MassiveCall') !== false && stripos($newLog, 'skipped') !== false, "exit=$code log=[" . substr($newLog, 0, 200) . ']');
// The usual overlap: cron starts a pass while the previous one is alive. The process guard stops it first.
$logSize = file_exists($cronLog) ? filesize($cronLog) : 0;
@mkdir('/var/run/magnus', 0777, true);
file_put_contents('/var/run/magnus/massivecallPid.php', "<" . "?php\n\$pid = " . getmypid() . ";\n?" . ">");
file_put_contents('/var/run/magnus/MassiveCallPid.php', "<" . "?php\n\$pid = " . getmypid() . ";\n?" . ">");
exec('php cron.php MassiveCall 2>&1', $overlapOutput, $overlapCode);
array_map('unlink', glob('/var/run/magnus/*Pid.php') ?: []);
clearstatcache();
$newLog = file_exists($cronLog) ? (string) file_get_contents($cronLog, false, null, $logSize) : '';
check('a pass stopped because the previous process is still alive is logged too', stripos($newLog, 'MassiveCall') !== false && stripos($newLog, 'skipped') !== false, 'log=[' . substr($newLog, 0, 200) . ']');
Yii::import('application.commands.MassiveCallCommand');
check('a pass that leaves no room before the next minute is reported as slow', MassiveCallCommand::isSlowPass(56.0) === true && MassiveCallCommand::isSlowPass(12.5) === false);

// ---------------------------------------------------------------------------
// Servers already on 8.0.0.16 get the optimizer cron entry and the missing indexes
// ---------------------------------------------------------------------------
Yii::import('application.commands.UpdateMysqlCommand');
$cronDir  = sys_get_temp_dir() . '/mbilling_test_cron_' . getmypid();
$cronFile = $cronDir . '/root';
$cronLine = '* * * * * flock -n /tmp/CampaignOptimizer.lock php /var/www/html/mbilling/cron.php CampaignOptimizer';
@mkdir($cronDir, 0700, true);
file_put_contents($cronFile, "* * * * * php /var/www/html/mbilling/cron.php massivecall\n0 3 * * * php /var/www/html/mbilling/cron.php CampaignOptimizer cleanup");
touch($cronDir, time() - 3600);
clearstatcache();
$added = UpdateMysqlCommand::ensureCronLine($cronFile, $cronLine);
clearstatcache();
$dirTouched = filemtime($cronDir) >= time() - 60;
$again      = UpdateMysqlCommand::ensureCronLine($cronFile, $cronLine);
$cron       = file_get_contents($cronFile);
$missing    = UpdateMysqlCommand::ensureCronLine($cronDir . '/missing/root', $cronLine);
@unlink($cronFile);
@rmdir($cronDir);
check(
    'the optimizer cron entry is added once, next to a cleanup-only entry, keeping the rest',
    $added === 'added' && $again === 'present' && substr_count($cron, $cronLine) === 1 && strpos($cron, 'cron.php massivecall') !== false
        && strpos($cron, "cleanup\n") !== false && substr($cron, -1) === "\n",
    json_encode([$added, $again, $cron])
);
check('adding the cron entry makes cron reload the crontab', $dirTouched);
check('a crontab that cannot be read is reported as a failure', $missing === 'failed', (string) $missing);

if (file_exists('/var/spool/cron/root') || file_exists('/var/spool/cron/crontabs/root')) {
    echo "skip - migration run (this machine has a root crontab the migrator would edit)\n";
} else {
    $versionBefore = scalar("SELECT config_value FROM pkg_configuration WHERE config_key = 'version'");
    run("UPDATE pkg_configuration SET config_value = '8.0.0.16' WHERE config_key = 'version'");
    run('ALTER TABLE pkg_campaign_optimizer_attempt DROP INDEX idx_att_status_reserved');
    if ((int) scalar("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'pkg_phonenumber' AND index_name = 'ix_dial'") > 0) {
        run('ALTER TABLE pkg_phonenumber DROP INDEX ix_dial');
    }
    runCommand('UpdateMysql');
    $dialIndex = db()->createCommand("SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'pkg_phonenumber' AND index_name = 'ix_dial' ORDER BY seq_in_index")->queryColumn();
    $hasIndex = (int) scalar("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'pkg_campaign_optimizer_attempt' AND index_name = 'idx_att_status_reserved'") > 0;
    $versionAfter = scalar("SELECT config_value FROM pkg_configuration WHERE config_key = 'version'");
    if (! $hasIndex) {
        run('ALTER TABLE pkg_campaign_optimizer_attempt ADD KEY idx_att_status_reserved (status, reserved_at)');
    }
    run("UPDATE pkg_configuration SET config_value = :v WHERE config_key = 'version'", [':v' => $versionBefore]);
    check('a database already on 8.0.0.16 receives the missing index', $hasIndex && $versionAfter === '8.0.0.18', 'index=' . var_export($hasIndex, true) . ' version=' . $versionAfter);
    check('the update adds the index MassiveCall uses to pick numbers', $dialIndex === ['id_phonebook', 'status', 'creationdate'], implode(',', $dialIndex));
}
check('a new installation has the index MassiveCall uses to pick numbers', strpos(file_get_contents($root . '/script/database.sql'), 'KEY `ix_dial` (`id_phonebook`,`status`,`creationdate`)') !== false);

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
