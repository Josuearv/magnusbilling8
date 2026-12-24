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
addOptimizerConfig(41, 'OBSERVATION', ['timezone' => $zoneA]);
addOptimizerConfig(42, 'OBSERVATION', ['timezone' => $zoneB]);
@unlink('/usr/local/src/magnus/sounds/idCampaign_41.wav');
@unlink('/usr/local/src/magnus/sounds/idCampaign_42.wav');

list($code, $output) = runCommand('MassiveCall', 'log');
check(
    "campaigns in $zoneA and $zoneB are both inside their own calling window",
    strpos($output, 'SEARCH NUMBER IN CAMPAIGN camp41') !== false && strpos($output, 'SEARCH NUMBER IN CAMPAIGN camp42') !== false,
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

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
