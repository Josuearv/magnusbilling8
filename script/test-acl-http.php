<?php
/**
 * Permission tests over HTTP: logs into the panel as a full administrator, as an
 * administrator limited to some client groups and as a client, and checks what each
 * one can read and change in the Campaign Optimizer, the manual reprocess and the
 * call recordings.
 *
 * Run: php script/test-acl-http.php
 *
 * It starts its own PHP web server on 127.0.0.1 for the duration of the run. It needs
 * a MariaDB database loaded from script/database.sql and DELETES users, groups,
 * campaigns and call records, so it refuses to run unless the database named in
 * /etc/asterisk/res_config_mysql.conf ends in "_test". It also writes small files
 * under /var/spool/asterisk/monitor. Never run it on a production server.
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
    echo "FAIL - $name\n" . ($detail !== '' ? '       ' . substr(preg_replace('/\s+/', ' ', (string) $detail), 0, 400) . "\n" : '');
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

// ---------------------------------------------------------------------------
// Local web server and a minimal browser
// ---------------------------------------------------------------------------
function freePort()
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name   = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function startServer($address, $docroot, $router = null)
{
    $command = ['php', '-S', $address, '-t', $docroot];
    if ($router !== null) {
        $command[] = $router;
    }
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    register_shutdown_function(function () use ($process) {
        @proc_terminate($process);
    });
    for ($i = 0; $i < 50; $i++) {
        $probe = @fsockopen(substr($address, 0, strrpos($address, ':')), (int) substr($address, strrpos($address, ':') + 1), $errno, $errstr, 0.2);
        if ($probe) {
            fclose($probe);
            return $process;
        }
        usleep(100000);
    }
    fwrite(STDERR, "Could not start the test web server on $address\n");
    exit(2);
}

class Panel
{
    private $base;
    private $jar;
    private $token = '';

    public function __construct($base)
    {
        $this->base = $base;
        $this->jar  = tempnam(sys_get_temp_dir(), 'mbacl');
        register_shutdown_function('unlink', $this->jar);
    }

    public function request($method, $path, array $params = [])
    {
        $url = $this->base . $path;
        if ($method === 'GET' && $params) {
            $url .= '?' . http_build_query($params);
        }
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar,
        ]);
        if ($method === 'POST') {
            $params['YII_CSRF_TOKEN'] = $this->token;
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($params));
        }
        $body = (string) curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        return ['code' => $code, 'body' => $body, 'json' => json_decode($body, true)];
    }

    public function get($path, array $params = [])
    {
        return $this->request('GET', $path, $params);
    }

    public function post($path, array $params = [])
    {
        return $this->request('POST', $path, $params);
    }

    /** Logs in the way the panel does. $loadMenu false stops right after the login request. */
    public function login($username, $password, $loadMenu = true)
    {
        $page = $this->get('site/index');
        if (preg_match('/CSRF_TOKEN = "([^"]+)"/', $page['body'], $match)) {
            $this->token = stripcslashes($match[1]);
        }
        $login = $this->post('authentication/login', ['user' => $username, 'password' => strtoupper(sha1($password))]);
        if ($loadMenu) {
            $this->get('authentication/check');
        }

        return isset($login['json']['success']) && $login['json']['success'] === $username;
    }

    /** Values of one column of a grid read. */
    public function column($path, $column, array $params = [])
    {
        $response = $this->get($path, $params + ['page' => 1, 'start' => 0, 'limit' => 100]);
        $rows     = is_array($response['json']) && isset($response['json']['rows']) && is_array($response['json']['rows']) ? $response['json']['rows'] : null;
        if ($rows === null) {
            return ['error' => substr(strip_tags($response['body']), 0, 300)];
        }
        $values = array_map(function ($row) use ($column) {
            return is_array($row) && array_key_exists($column, $row) ? $row[$column] : null;
        }, $rows);
        sort($values);

        return $values;
    }
}

// ---------------------------------------------------------------------------
// Fixtures: two clients in different groups, and an administrator limited to the first
// ---------------------------------------------------------------------------
const PASSWORD = 'acl-test-pass';

function insert($table, array $columns)
{
    $names  = implode(',', array_map(function ($c) { return "`$c`"; }, array_keys($columns)));
    $marks  = implode(',', array_map(function ($c) { return ":$c"; }, array_keys($columns)));
    $params = [];
    foreach ($columns as $k => $v) {
        $params[":$k"] = $v;
    }
    run("INSERT INTO $table ($names) VALUES ($marks)", $params);
}

function resetData()
{
    run('SET FOREIGN_KEY_CHECKS = 0');
    foreach ([
        'pkg_campaign_optimizer_attempt', 'pkg_campaign_optimizer_state', 'pkg_campaign_optimizer_daily',
        'pkg_campaign_optimizer_config', 'pkg_campaign_failed_analytics', 'pkg_campaign_report',
        'pkg_campaign_optimizer_schedule', 'pkg_campaign_optimizer_audio',
        'pkg_cdr_failed', 'pkg_cdr', 'pkg_restrict_phone', 'pkg_campaign_phonebook', 'pkg_phonenumber',
        'pkg_phonebook', 'pkg_campaign', 'pkg_group_user_group',
    ] as $table) {
        run("DELETE FROM $table");
    }
    run('DELETE FROM pkg_user WHERE id > 1');
    run('DELETE FROM pkg_group_module WHERE id_group > 3');
    run('DELETE FROM pkg_group_user WHERE id > 3');
    run("DELETE FROM pkg_servers WHERE name = 'acl-test-remote'");
    // The panel blocks an address after three requests it takes for SQL injection.
    run("DELETE FROM pkg_log WHERE description LIKE '%SQL inject%'");
    run("DELETE FROM pkg_firewall WHERE ip = '127.0.0.1'");
    run('SET FOREIGN_KEY_CHECKS = 1');
}

function addUser($id, $username, $idGroup, $isAdmin)
{
    insert('pkg_user', [
        'id' => $id, 'id_user' => 1, 'id_group' => $idGroup, 'username' => $username,
        // Administrators store the SHA1 of the password; clients store it as typed.
        'password' => $isAdmin ? sha1(PASSWORD) : PASSWORD,
        'credit' => 100, 'active' => 1, 'callingcard_pin' => 100000 + $id,
    ]);
}

function fixtures()
{
    resetData();

    insert('pkg_group_user', ['id' => 10, 'name' => 'Limited admin', 'id_user_type' => 1]);
    insert('pkg_group_user', ['id' => 11, 'name' => 'Clients B', 'id_user_type' => 3]);
    insert('pkg_group_user', ['id' => 12, 'name' => 'Limited admin without optimizer', 'id_user_type' => 1]);
    // Groups 10 and 12 only see the users of group 3.
    insert('pkg_group_user_group', ['id_group_user' => 10, 'id_group' => 3]);
    insert('pkg_group_user_group', ['id_group_user' => 12, 'id_group' => 3]);
    run('INSERT INTO pkg_group_module (id_group, id_module, action, show_menu, createShortCut, createQuickStart)
         SELECT 10, id_module, action, show_menu, createShortCut, createQuickStart FROM pkg_group_module WHERE id_group = 1');
    run("INSERT INTO pkg_group_module (id_group, id_module, action, show_menu, createShortCut, createQuickStart)
         SELECT 12, gm.id_module, gm.action, gm.show_menu, gm.createShortCut, gm.createQuickStart
         FROM pkg_group_module gm JOIN pkg_module m ON m.id = gm.id_module
         WHERE gm.id_group = 1 AND m.module != 'campaignoptimizerconfig'");

    addUser(49, 'fulladmin', 1, true);
    addUser(50, 'ladmin', 10, true);
    addUser(53, 'ladmin2', 12, true);
    addUser(51, 'clienta', 3, false);
    addUser(52, 'clientb', 11, false);

    foreach ([[61, 51, 71, 601, '573001110001'], [62, 52, 72, 602, '573002220002']] as $set) {
        list($idPhonebook, $idUser, $idCampaign, $idNumber, $number) = $set;
        insert('pkg_phonebook', ['id' => $idPhonebook, 'id_user' => $idUser, 'name' => "pb$idPhonebook", 'status' => 1]);
        insert('pkg_campaign', ['id' => $idCampaign, 'id_user' => $idUser, 'name' => "camp$idCampaign", 'status' => 1, 'audio' => 'original.wav']);
        insert('pkg_campaign_phonebook', ['id_campaign' => $idCampaign, 'id_phonebook' => $idPhonebook]);
        run(
            "INSERT INTO pkg_phonenumber (id, id_phonebook, number, status, try, creationdate) VALUES (:id, :p, :n, 2, 3, NOW() - INTERVAL 1 DAY)",
            [':id' => $idNumber, ':p' => $idPhonebook, ':n' => $number]
        );
        insert('pkg_campaign_optimizer_config', ['id_campaign' => $idCampaign, 'activated' => 1, 'mode' => 'OBSERVATION', 'max_daily_attempts' => 6]);
        insert('pkg_campaign_optimizer_state', ['id_campaign' => $idCampaign, 'id_phonenumber' => $idNumber, 'policy_status' => 'TEMP_SUSPENDED', 'suspension_reason' => 'TEST']);
        run(
            "INSERT INTO pkg_campaign_failed_analytics (id_campaign, canonical_number, local_date, total_fails, fails_noanswer, status_cache, last_attempt_at)
             VALUES (:c, :n, CURDATE(), 4, 4, 'TEMP_SUSPENDED', NOW())",
            [':c' => $idCampaign, ':n' => $number]
        );
        run(
            "INSERT INTO pkg_campaign_optimizer_audio (id_campaign, version_tag, file_path, sha256_checksum, file_size_bytes, format, is_active)
             VALUES (:c, 'v1', :f, :h, 4, 'wav', 1)",
            [':c' => $idCampaign, ':f' => "/opt/audio1/idCampaign_$idCampaign.wav", ':h' => hash('sha256', "audio$idCampaign")]
        );
    }
}

function policyOf($idPhonenumber)
{
    return (string) scalar('SELECT policy_status FROM pkg_campaign_optimizer_state WHERE id_phonenumber = :p', [':p' => $idPhonenumber]);
}

$base = 'http://127.0.0.1:' . ($port = freePort()) . '/index.php/';
startServer('127.0.0.1:' . $port, $root);

fixtures();

$full = new Panel($base);
check('the full administrator can log in', $full->login('fulladmin', PASSWORD));
$limited = new Panel($base);
check('the limited administrator can log in', $limited->login('ladmin', PASSWORD));
$client = new Panel($base);
check('the client can log in', $client->login('clienta', PASSWORD));

// ---------------------------------------------------------------------------
// Campaign Optimizer: what a limited administrator can read
// ---------------------------------------------------------------------------
foreach ([
    'campaignoptimizerconfig/read'    => 'optimizer settings',
    'campaignfailedanalytics/read'    => 'failed-number analytics',
    'campaignoptimizerstate/read'     => 'optimizer suspensions',
    'campaignoptimizeraudio/read'     => 'optimizer audios',
] as $path => $label) {
    $all = $full->column($path, 'id_campaign');
    check("the full administrator reads the $label of every client", $all == [71, 72], json_encode($all));
    $own = $limited->column($path, 'id_campaign');
    check("the limited administrator reads only the $label of its clients", $own == [71], json_encode($own));
}

$kpis = $limited->get('campaignfailedanalytics/getKpis', ['id_campaign' => 72]);
check(
    'the limited administrator gets no figures for a campaign outside its groups',
    (int) ($kpis['json']['kpis']['total_failures_today'] ?? -1) === 0 || ($kpis['json']['success'] ?? null) === false,
    $kpis['body']
);
$kpis = $limited->get('campaignfailedanalytics/getKpis');
check('the limited administrator totals count only its clients', (int) ($kpis['json']['kpis']['total_failures_today'] ?? -1) === 4, $kpis['body']);
$kpis = $full->get('campaignfailedanalytics/getKpis');
check('the full administrator totals count every client', (int) ($kpis['json']['kpis']['total_failures_today'] ?? -1) === 8, $kpis['body']);

// ---------------------------------------------------------------------------
// Campaign Optimizer: what a limited administrator can change
// ---------------------------------------------------------------------------
fixtures();
$limited->post('campaignfailedanalytics/reactivate', ['id_campaign' => 72, 'number' => '573002220002']);
check('the limited administrator cannot reactivate a number of another group', policyOf(602) === 'TEMP_SUSPENDED', policyOf(602));
$idRow = (int) scalar('SELECT id FROM pkg_campaign_failed_analytics WHERE id_campaign = 72');
$limited->post('campaignfailedanalytics/reactivate', ['id' => $idRow]);
check('nor by the id of the analytics row', policyOf(602) === 'TEMP_SUSPENDED', policyOf(602));
$limited->post('campaignfailedanalytics/reactivate', ['id_campaign' => 71, 'number' => '573001110001']);
check('the limited administrator can reactivate a number of its own clients', policyOf(601) !== 'TEMP_SUSPENDED', policyOf(601));

fixtures();
$limited->post('campaignfailedanalytics/restrict', ['id_campaign' => 72, 'number' => '573002220002']);
check('the limited administrator cannot restrict a number of another group', (int) scalar('SELECT COUNT(*) FROM pkg_restrict_phone WHERE id_user = 52') === 0 && policyOf(602) === 'TEMP_SUSPENDED');
$limited->post('campaignfailedanalytics/restrict', ['id_campaign' => 71, 'number' => '573001110001']);
check('the limited administrator can restrict a number of its own clients', (int) scalar('SELECT COUNT(*) FROM pkg_restrict_phone WHERE id_user = 51') === 1);

$idConfig = (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 72');
$limited->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig, 'id_campaign' => 72, 'max_calls_daily_per_recipient' => 99, 'max_daily_attempts' => 99])]);
check('the limited administrator cannot change the optimizer settings of another group', (int) scalar('SELECT max_daily_attempts FROM pkg_campaign_optimizer_config WHERE id_campaign = 72') === 6);
$idConfig = (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 71');
$limited->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig, 'id_campaign' => 72])]);
check('nor move one of its settings to a campaign of another group', (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_config WHERE id_campaign = 71') === 1);
$saved = $limited->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig, 'id_campaign' => 71, 'max_calls_daily_per_recipient' => 4, 'max_daily_attempts' => 4])]);
check('the limited administrator can change the optimizer settings of its own clients', (int) scalar('SELECT max_daily_attempts FROM pkg_campaign_optimizer_config WHERE id_campaign = 71') === 4, $saved['body']);
$limited->post('campaignoptimizerconfig/destroy', ['rows' => json_encode(['id' => (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 72')])]);
check('the limited administrator cannot delete the optimizer settings of another group', (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_config WHERE id_campaign = 72') === 1);

$rotate = $limited->post('campaignoptimizerconfig/rotateAudioNow', ['id_campaign' => 72]);
check('the limited administrator cannot rotate the audio of another group', ($rotate['json']['success'] ?? null) === false && stripos($rotate['body'], 'OBSERVATION') === false && stripos($rotate['body'], 'rotate') === false, $rotate['body']);
$export = $limited->get('campaignoptimizerconfig/csv', ['columns' => json_encode([['header' => 'Campaign', 'dataIndex' => 'id_campaign']])]);
check('the limited administrator cannot export the optimizer settings of every client', strpos($export['body'], '72') === false, $export['body']);
$runNow = $limited->post('campaignoptimizerconfig/runNow');
check('the limited administrator cannot run the optimizer for every campaign', ($runNow['json']['success'] ?? null) === false, $runNow['body']);

fixtures();
$noModule = new Panel($base);
$noModule->login('ladmin2', PASSWORD);
$noModule->post('campaignfailedanalytics/reactivate', ['id_campaign' => 71, 'number' => '573001110001']);
check('an administrator without the optimizer module cannot use its actions', policyOf(601) === 'TEMP_SUSPENDED', policyOf(601));
// The panel sets its "limited" flag when it loads the menu; a client that skips that step is still limited.
$direct = new Panel($base);
$direct->login('ladmin', PASSWORD, false);
$direct->post('campaignfailedanalytics/reactivate', ['id_campaign' => 72, 'number' => '573002220002']);
$direct->post('campaignfailedanalytics/restrict', ['id_campaign' => 72, 'number' => '573002220002']);
check('the limit holds for a session that never loaded the panel menu', policyOf(602) === 'TEMP_SUSPENDED', policyOf(602));

fixtures();
$client->post('campaignfailedanalytics/reactivate', ['id_campaign' => 71, 'number' => '573001110001']);
check('a client cannot use the optimizer actions', policyOf(601) === 'TEMP_SUSPENDED', policyOf(601));

// ---------------------------------------------------------------------------
// Manual reprocess of phone numbers
// ---------------------------------------------------------------------------
$byPhonebook = function ($idPhonebook) {
    return ['filter' => json_encode([['type' => 'numeric', 'field' => 'id_phonebook', 'value' => $idPhonebook, 'comparison' => 'eq']])];
};
$statusOf = function ($id) {
    return (int) scalar('SELECT status FROM pkg_phonenumber WHERE id = :id', [':id' => $id]);
};
fixtures();
$limited->post('phoneNumber/reprocesar', $byPhonebook(62));
check('the limited administrator cannot reprocess numbers of another group', $statusOf(602) === 2, 'status=' . $statusOf(602));
$limited->post('phoneNumber/reprocesar', $byPhonebook(61));
check('the limited administrator can reprocess numbers of its own clients', $statusOf(601) === 1, 'status=' . $statusOf(601));
$full->post('phoneNumber/reprocesar', $byPhonebook(62));
check('the full administrator can reprocess numbers of any client', $statusOf(602) === 1, 'status=' . $statusOf(602));

// ---------------------------------------------------------------------------
// Call recordings
// ---------------------------------------------------------------------------
function removeTree($dir)
{
    foreach (glob($dir . '/*') ?: [] as $entry) {
        is_dir($entry) ? removeTree($entry) : unlink($entry);
    }
    @rmdir($dir);
}

function addCall($id, $idUser, $uniqueid, $number, $idServer = null)
{
    insert('pkg_cdr', ['id' => $id, 'id_user' => $idUser, 'uniqueid' => $uniqueid, 'calledstation' => $number, 'src' => 'acltest', 'id_server' => $idServer]);
}

function addRecording($username, $name, $content)
{
    @mkdir("/var/spool/asterisk/monitor/$username", 0777, true);
    file_put_contents("/var/spool/asterisk/monitor/$username/$name", $content);
}

$recordingLeftovers = function () {
    return array_merge(
        glob('/var/www/html/mbilling/tmp/*1700000*') ?: [],
        glob('/var/www/html/mbilling/tmp/records_*') ?: [],
        glob(sys_get_temp_dir() . '/mbrec*') ?: []
    );
};

fixtures();
removeTree('/var/spool/asterisk/monitor/clienta');
removeTree('/var/spool/asterisk/monitor/clientb');
array_map('unlink', $recordingLeftovers());
// The uniqueid of client A's call is the beginning of the uniqueid of client B's call.
addCall(901, 51, '1700000000.5', '573001110001');
addCall(902, 52, '1700000000.50', '573002220002');
addRecording('clientb', 'sip-573002220002.1700000000.50.gsm', 'AUDIO-OF-CLIENT-B');

$download = $full->get('call/downloadRecord', ['id' => 901]);
check('a call without recording never gets the recording of a similar call of another client', strpos($download['body'], 'AUDIO-OF-CLIENT-B') === false, $download['body']);
addRecording('clientb', 'sip-573001110001.1700000000.5.gsm', 'SAME-ID-IN-ANOTHER-FOLDER');
$download = $full->get('call/downloadRecord', ['id' => 901]);
check('nor a file with the same call id stored in the folder of another client', strpos($download['body'], 'SAME-ID-IN-ANOTHER-FOLDER') === false, $download['body']);
addRecording('clienta', 'sip-573001110001.1700000000.5.gsm', 'AUDIO-OF-CLIENT-A');
$download = $full->get('call/downloadRecord', ['id' => 901]);
check('a call gets its own recording', $download['body'] === 'AUDIO-OF-CLIENT-A', $download['body']);
$download = $full->get('call/downloadRecord', ['id' => 902]);
check('the other call still gets its own recording', $download['body'] === 'AUDIO-OF-CLIENT-B', $download['body']);
$download = $client->get('call/downloadRecord', ['id' => 902]);
check('a client cannot download the recording of another client', strpos($download['body'], 'AUDIO-OF-CLIENT-B') === false, $download['body']);
$download = $limited->get('call/downloadRecord', ['id' => 902]);
check('the limited administrator cannot download a recording of another group', strpos($download['body'], 'AUDIO-OF-CLIENT-B') === false, $download['body']);

$tarEntries = function ($body) {
    // A new name each time: PharData remembers an archive by its path.
    $file = sys_get_temp_dir() . '/acltest_' . getmypid() . '_' . uniqid() . '.tar.gz';
    file_put_contents($file, $body);
    $names = [];
    try {
        foreach (new RecursiveIteratorIterator(new PharData($file)) as $entry) {
            $names[] = $entry->getFilename();
        }
    } catch (Exception $e) {
        $names = ['not-an-archive: ' . substr($body, 0, 120)];
    }
    @unlink($file);
    sort($names);
    return $names;
};
$byCaller  = ['filter' => json_encode([['type' => 'string', 'field' => 'src', 'value' => 'acltest', 'comparison' => 'eq']])];
$download  = $full->get('call/downloadRecord', $byCaller);
check('the full administrator downloads the recordings of a filter in one archive', count($tarEntries($download['body'])) === 2, json_encode($tarEntries($download['body'])));
$download  = $limited->get('call/downloadRecord', $byCaller);
$entries   = $tarEntries($download['body']);
check('the limited administrator archive holds only recordings of its clients', $entries === ['sip-573001110001.1700000000.5.gsm'], json_encode($entries));
check('no archive is left behind on the server', $recordingLeftovers() === [], json_encode($recordingLeftovers()));

// A recording kept on another Asterisk server is fetched, delivered and not kept in the web folder.
$remotePort   = freePort();
$remoteRouter = sys_get_temp_dir() . '/acltest_remote_' . getmypid() . '.php';
file_put_contents($remoteRouter, '<?php if (strpos($_SERVER["REQUEST_URI"], "/mbilling/record.php") === 0 && ($_GET["id"] ?? "") === "1700000001.7") { echo "AUDIO-FROM-REMOTE-SERVER"; } else { http_response_code(404); }');
register_shutdown_function('unlink', $remoteRouter);
startServer('127.0.0.2:' . $remotePort, sys_get_temp_dir(), $remoteRouter);
insert('pkg_servers', ['id' => 900, 'name' => 'acl-test-remote', 'host' => '127.0.0.2:' . $remotePort, 'password' => 'x', 'port' => '5038', 'description' => 'test', 'type' => 'asterisk', 'status' => 1]);
addCall(903, 51, '1700000001.7', '573001110001', 900);
$download = $full->get('call/downloadRecord', ['id' => 903]);
check('a recording kept on another server is fetched and delivered', $download['body'] === 'AUDIO-FROM-REMOTE-SERVER', $download['body']);
check('the fetched copy is not left on the server', $recordingLeftovers() === [], json_encode($recordingLeftovers()));

removeTree('/var/spool/asterisk/monitor/clienta');
removeTree('/var/spool/asterisk/monitor/clientb');
array_map('unlink', $recordingLeftovers());
run("DELETE FROM pkg_servers WHERE name = 'acl-test-remote'");
run('DELETE FROM pkg_cdr');

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
