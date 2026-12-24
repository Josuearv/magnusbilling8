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
        "INSERT INTO pkg_user (id, id_user, id_group, username, password, credit, active) VALUES (:id, 1, 3, :u, 'x', 100, 1)",
        [':id' => $id, ':u' => $username]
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

function addNumber($id, $idPhonebook, $number, $status)
{
    run(
        "INSERT INTO pkg_phonenumber (id, id_phonebook, number, status, try) VALUES (:id, :p, :n, :s, 1)",
        [':id' => $id, ':p' => $idPhonebook, ':n' => $number, ':s' => $status]
    );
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

function runCommand($name)
{
    @mkdir('/var/run/magnus', 0777, true);
    exec('php cron.php ' . escapeshellarg($name) . ' 2>&1', $output, $code);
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

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
