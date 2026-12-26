<?php
/**
 * Permission tests over HTTP: logs into the panel as a full administrator, as an
 * administrator limited to some client groups and as a client, and checks what each
 * one can read and change in the Campaign Optimizer, the manual reprocess, the call
 * recordings and the standard lists, exports, saves and deletes of the panel.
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
    run("DELETE gm FROM pkg_group_module gm JOIN pkg_module m ON m.id = gm.id_module WHERE gm.id_group = 3 AND m.module IN ('campaignoptimizerconfig', 'campaign')");
    run('DELETE FROM pkg_group_user WHERE id > 3');
    // A failed run of the group checks can leave the client group as an administrator group.
    run('UPDATE pkg_group_user SET id_user_type = 3 WHERE id = 3');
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

// script/database.sql is the schema of version 8.0.0.0; saving a campaign needs two columns that the
// migration to 8.0.0.3 adds on a real installation.
foreach ([
    'whatsapp_template_name'     => "VARCHAR(512) NOT NULL DEFAULT 'hello_world'",
    'whatsapp_template_language' => "VARCHAR(20) NOT NULL DEFAULT 'en_US'",
] as $column => $definition) {
    if (! scalar("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'pkg_campaign' AND column_name = :c", [':c' => $column])) {
        run("ALTER TABLE pkg_campaign ADD `$column` $definition");
    }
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
// The route cannot be swapped with an "r" parameter after the checks looked at the path
// ---------------------------------------------------------------------------
fixtures();
$idConfig72 = (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 72');
$limited->post('campaignoptimizerconfig/read?r=campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig72, 'id_campaign' => 72, 'max_calls_daily_per_recipient' => 99, 'max_daily_attempts' => 99])]);
check('an "r" parameter does not let the limited administrator save settings of another group', (int) scalar('SELECT max_daily_attempts FROM pkg_campaign_optimizer_config WHERE id_campaign = 72') === 6);
$limited->post('campaignoptimizerconfig/read?r=campaignoptimizerconfig/destroy', ['rows' => json_encode(['id' => $idConfig72])]);
check('nor delete them', (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_config WHERE id_campaign = 72') === 1);
$swapped = $limited->post('campaignoptimizerconfig/read?r=campaignoptimizerconfig/runNow');
check('nor run the optimizer for every campaign', stripos($swapped['body'], 'executed') === false, $swapped['body']);
$swapped = $limited->get('campaignoptimizerconfig/read', ['r' => 'campaignoptimizerconfig/csv', 'columns' => json_encode([['header' => 'Campaign', 'dataIndex' => 'id_campaign']])]);
check('nor export the settings of every client', ! preg_match('/\b72\b/', $swapped['body']) || isset($swapped['json']['rows']), substr($swapped['body'], 0, 200));
$swapped = $full->get('site/read', ['r' => 'campaignoptimizerconfig/read']);
check('the path alone decides which page answers', ! isset($swapped['json']['rows']), substr($swapped['body'], 0, 200));

// ---------------------------------------------------------------------------
// What a limited administrator can reach through its own campaigns
// ---------------------------------------------------------------------------
fixtures();
$idConfig71 = (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 71');
$pathBefore = scalar('SELECT audio_source_path FROM pkg_campaign_optimizer_config WHERE id_campaign = 71');
$limited->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig71, 'id_campaign' => 71, 'audio_pool_directory' => '/var/spool/asterisk/monitor', 'audio_source_path' => '/var/spool/asterisk/monitor', 'max_calls_daily_per_recipient' => 5, 'max_daily_attempts' => 5])]);
check('the limited administrator cannot point the audio folder of a campaign to another place on the server', scalar('SELECT audio_source_path FROM pkg_campaign_optimizer_config WHERE id_campaign = 71') === $pathBefore, (string) scalar('SELECT audio_source_path FROM pkg_campaign_optimizer_config WHERE id_campaign = 71'));
check('the rest of that change is saved', (int) scalar('SELECT max_daily_attempts FROM pkg_campaign_optimizer_config WHERE id_campaign = 71') === 5);
$full->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig71, 'id_campaign' => 71, 'audio_pool_directory' => '/opt/acl-test-audio'])]);
check('the full administrator can change the audio folder', scalar('SELECT audio_source_path FROM pkg_campaign_optimizer_config WHERE id_campaign = 71') === '/opt/acl-test-audio', (string) scalar('SELECT audio_source_path FROM pkg_campaign_optimizer_config WHERE id_campaign = 71'));
$limited->post('campaignoptimizeraudio/save', ['rows' => json_encode(['id' => 0, 'id_campaign' => 71, 'file_path' => '/var/spool/asterisk/monitor/clientb/x.gsm', 'version_tag' => 'x', 'sha256_checksum' => str_repeat('a', 64), 'file_size_bytes' => 10, 'format' => 'gsm', 'is_active' => 1])]);
check('nor register a file of the server as campaign audio', (int) scalar("SELECT COUNT(*) FROM pkg_campaign_optimizer_audio WHERE file_path LIKE '%clientb%'") === 0);
$leak = $limited->post('campaignoptimizerstate/save', ['rows' => json_encode(['id' => 0, 'id_campaign' => 71, 'id_phonenumber' => 602, 'policy_status' => 'TEMP_SUSPENDED'])]);
check('a suspension for its campaign cannot name a contact of another group', (int) scalar('SELECT COUNT(*) FROM pkg_campaign_optimizer_state WHERE id_campaign = 71 AND id_phonenumber = 602') === 0 && strpos($leak['body'], '573002220002') === false, substr($leak['body'], 0, 200));

// A client group that was given the optimizer module still cannot use it: it is an administrator tool.
fixtures();
run("INSERT INTO pkg_group_module (id_group, id_module, action, show_menu, createShortCut, createQuickStart)
     SELECT 3, id, 'crud', 1, 0, 0 FROM pkg_module WHERE module = 'campaignoptimizerconfig'");
$granted = new Panel($base);
$granted->login('clienta', PASSWORD);
$kpis = $granted->get('campaignfailedanalytics/getKpis');
check('a client with the optimizer module gets no totals of other clients', (int) ($kpis['json']['data']['total_fails'] ?? 0) === 0, substr($kpis['body'], 0, 200));
$granted->post('campaignoptimizerconfig/save', ['rows' => json_encode(['id' => $idConfig72 = (int) scalar('SELECT id FROM pkg_campaign_optimizer_config WHERE id_campaign = 72'), 'id_campaign' => 72, 'max_daily_attempts' => 99])]);
$granted->post('campaignoptimizerstate/destroy', ['rows' => json_encode(['id' => (int) scalar('SELECT id FROM pkg_campaign_optimizer_state WHERE id_phonenumber = 602')])]);
check('nor changes or deletes optimizer data of another client', (int) scalar('SELECT max_daily_attempts FROM pkg_campaign_optimizer_config WHERE id_campaign = 72') === 6 && policyOf(602) === 'TEMP_SUSPENDED');
run("DELETE gm FROM pkg_group_module gm JOIN pkg_module m ON m.id = gm.id_module WHERE gm.id_group = 3 AND m.module = 'campaignoptimizerconfig'");

// ---------------------------------------------------------------------------
// The limited administrator in the standard modules: lists, exports, saves and deletes
// ---------------------------------------------------------------------------
function injectionLog()
{
    return (int) scalar("SELECT COUNT(*) FROM pkg_log WHERE description LIKE '%SQL inject%'");
}

fixtures();
foreach ([
    'campaign/read'    => ['campaigns', [71, 72], [71]],
    'phoneBook/read'   => ['phonebooks', [61, 62], [61]],
    'phoneNumber/read' => ['phone numbers', [601, 602], [601]],
] as $path => $case) {
    $all = $full->column($path, 'id');
    check("the full administrator lists the {$case[0]} of every client", $all == $case[1], json_encode($all));
    $own = $limited->column($path, 'id');
    check("the limited administrator lists only the {$case[0]} of its clients", $own == $case[2], json_encode($own));
}
$groups = $limited->column('groupUser/read', 'id');
check('the limited administrator gets only its groups to choose from', $groups == [3], json_encode($groups));
$users = $limited->column('user/read', 'username');
check('the limited administrator lists only the users of its groups', $users == ['clienta'], json_encode($users));
check('listing as a limited administrator is not taken for an attack', injectionLog() === 0 && (int) scalar("SELECT COUNT(*) FROM pkg_firewall WHERE ip = '127.0.0.1'") === 0, 'log=' . injectionLog());

$export = $limited->get('campaign/csv', ['columns' => json_encode([['header' => 'Name', 'dataIndex' => 'name']])]);
check('the limited administrator exports only the campaigns of its clients', strpos($export['body'], 'camp71') !== false && strpos($export['body'], 'camp72') === false, substr($export['body'], 0, 200));
$export = $full->get('campaign/csv', ['columns' => json_encode([['header' => 'Name', 'dataIndex' => 'name']])]);
check('the full administrator exports the campaigns of every client', strpos($export['body'], 'camp71') !== false && strpos($export['body'], 'camp72') !== false, substr($export['body'], 0, 200));

// Every module with a standard list: where the full administrator gets a list, the limited one gets a
// list too (never a server error, never a block), and no row of a user outside its groups.
$foreign = array_map('intval', db()->createCommand('SELECT id FROM pkg_user WHERE id_group NOT IN (SELECT id_group FROM pkg_group_user_group WHERE id_group_user = 10)')->queryColumn());
// Modules the panel deliberately leaves outside the limit (shared settings, plans, trunks...).
Yii::import('application.components.*');
$exempt  = (new ReflectionClass('Controller'))->getDefaultProperties()['nofilterPerAdminGroup'];
$broken  = [];
$leaks   = [];
$listed  = 0;
foreach (glob($root . '/protected/controllers/*Controller.php') as $file) {
    if (! preg_match('/abstractModel\s*=\s*\w+::model\(\)/', file_get_contents($file))) {
        continue;
    }
    $module   = lcfirst(basename($file, 'Controller.php'));
    $params   = ['page' => 1, 'start' => 0, 'limit' => 50];
    $expected = $full->get("$module/read", $params);
    if (! isset($expected['json']['rows']) || ! is_array($expected['json']['rows'])) {
        continue; // not a list in this installation (no table, needs Asterisk...)
    }
    $listed++;
    $answer = $limited->get("$module/read", $params);
    if (! isset($answer['json']['rows']) || ! is_array($answer['json']['rows']) || ($answer['json']['success'] ?? null) === false) {
        $broken[] = $module . ': ' . substr(preg_replace('/\s+/', ' ', strip_tags($answer['body'])), 0, 160);
        continue;
    }
    foreach ($answer['json']['rows'] as $row) {
        if (is_array($row) && isset($row['id_user']) && in_array((int) $row['id_user'], $foreign, true) && $module !== 'user' && ! in_array($module, $exempt, true)) {
            $leaks[$module] = $module;
        }
    }
}
check('the limited administrator gets a list wherever the full administrator gets one', $listed > 50 && ! $broken, "$listed lists; " . implode(' | ', $broken));
check('and none of them shows rows of users outside its groups', ! $leaks, implode(', ', $leaks));
check('none of those lists is taken for an attack', injectionLog() === 0 && (int) scalar("SELECT COUNT(*) FROM pkg_firewall WHERE ip = '127.0.0.1'") === 0, (string) scalar("SELECT GROUP_CONCAT(CONCAT(id_user, ': ', LEFT(description, 200)) SEPARATOR ' | ') FROM pkg_log WHERE description LIKE '%SQL inject%'"));

// A request that carries a subquery of its own is still refused.
$attack = $limited->get('campaign/read', ['page' => 1, 'start' => 0, 'limit' => 25, 'filter' => json_encode([['type' => 'string', 'comparison' => 'eq', 'field' => 'name', 'value' => "x' OR id IN (SELECT id FROM pkg_user)"]])]);
check('a filter from the request with a subquery is still refused', empty($attack['json']['rows']) && injectionLog() === 1, substr($attack['body'], 0, 200) . ' log=' . injectionLog());
run("DELETE FROM pkg_log WHERE description LIKE '%SQL inject%'");

// Saving by id.
fixtures();
$name = function ($table, $id) { return (string) scalar("SELECT name FROM $table WHERE id = :id", [':id' => $id]); };
$limited->post('campaign/save', ['rows' => json_encode(['id' => 72, 'name' => 'taken'])]);
check('the limited administrator cannot change a campaign of another group', $name('pkg_campaign', 72) === 'camp72', $name('pkg_campaign', 72));
$limited->post('campaign/save', ['rows' => json_encode(['id' => 71, 'id_user' => 52])]);
check('nor hand one of its campaigns to a client of another group', (int) scalar('SELECT id_user FROM pkg_campaign WHERE id = 71') === 51);
$limited->post('campaign/save', ['rows' => json_encode(['id' => 0, 'id_user' => 52, 'name' => 'planted', 'status' => 1])]);
check('nor create a campaign for a client of another group', (int) scalar("SELECT COUNT(*) FROM pkg_campaign WHERE id_user = 52") === 1);
$saved = $limited->post('campaign/save', ['rows' => json_encode(['id' => 71, 'name' => 'mine71'])]);
check('the limited administrator can change a campaign of its own clients', $name('pkg_campaign', 71) === 'mine71', substr($saved['body'], 0, 200));
$saved = $full->post('campaign/save', ['rows' => json_encode(['id' => 72, 'name' => 'by-full-admin'])]);
check('the full administrator can change the campaign of any client', $name('pkg_campaign', 72) === 'by-full-admin', substr($saved['body'], 0, 200));

// The phonebooks of a campaign are the numbers it dials.
$books = function ($idCampaign) {
    return array_map('intval', db()->createCommand('SELECT id_phonebook FROM pkg_campaign_phonebook WHERE id_campaign = :c ORDER BY id_phonebook')->queryColumn([':c' => $idCampaign]));
};
$limited->post('campaign/save', ['rows' => json_encode(['id' => 71, 'id_phonebook' => [61, 62]])]);
check('the limited administrator cannot make a campaign dial a phonebook of another group', $books(71) == [61], json_encode($books(71)));
run('DELETE FROM pkg_campaign_phonebook WHERE id_campaign = 71 AND id_phonebook != 61');
// The client group of script/database.sql has no campaign module; this client gets it for these checks.
run("INSERT INTO pkg_group_module (id_group, id_module, action, show_menu, createShortCut, createQuickStart) SELECT 3, id, 'crud', 1, 0, 0 FROM pkg_module WHERE module = 'campaign'");
$dialer = new Panel($base);
$dialer->login('clienta', PASSWORD);
$saved = $dialer->post('campaign/save', ['rows' => json_encode(['id' => 71, 'frequency' => 0, 'status' => 1, 'id_phonebook' => [61, 62]])]);
check('nor can a client make its campaign dial the phonebook of another client', $books(71) == [61], json_encode($books(71)) . ' ' . substr($saved['body'], 0, 200));
insert('pkg_phonebook', ['id' => 63, 'id_user' => 51, 'name' => 'pb63', 'status' => 1]);
$saved = $limited->post('campaign/save', ['rows' => json_encode(['id' => 71, 'id_phonebook' => [61, 63]])]);
check('the limited administrator can give a campaign another phonebook of its clients', $books(71) == [61, 63], substr($saved['body'], 0, 300));
$saved = $dialer->post('campaign/save', ['rows' => json_encode(['id' => 71, 'frequency' => 0, 'status' => 1, 'id_phonebook' => [63]])]);
check('and a client can choose among its own phonebooks', $books(71) == [63], substr($saved['body'], 0, 300));
run("DELETE gm FROM pkg_group_module gm JOIN pkg_module m ON m.id = gm.id_module WHERE gm.id_group = 3 AND m.module = 'campaign'");

$limited->post('phoneBook/save', ['rows' => json_encode(['id' => 62, 'name' => 'taken'])]);
check('the limited administrator cannot change a phonebook of another group', $name('pkg_phonebook', 62) === 'pb62', $name('pkg_phonebook', 62));
$limited->post('phoneNumber/save', ['rows' => json_encode(['id' => 602, 'name' => 'taken'])]);
check('nor a phone number of another group', (string) scalar('SELECT name FROM pkg_phonenumber WHERE id = 602') !== 'taken');
$limited->post('phoneNumber/save', ['rows' => json_encode(['id' => 601, 'id_phonebook' => 62])]);
check('nor move one of its numbers into a phonebook of another group', (int) scalar('SELECT id_phonebook FROM pkg_phonenumber WHERE id = 601') === 61);
$limited->post('phoneNumber/save', ['rows' => json_encode(['id' => 0, 'id_phonebook' => 62, 'number' => '573002220099'])]);
check('nor add a number to a phonebook of another group', (int) scalar('SELECT COUNT(*) FROM pkg_phonenumber WHERE id_phonebook = 62') === 1);
$saved = $limited->post('phoneNumber/save', ['rows' => json_encode(['id' => 601, 'name' => 'mine'])]);
check('the limited administrator can change a phone number of its own clients', (string) scalar('SELECT name FROM pkg_phonenumber WHERE id = 601') === 'mine', substr($saved['body'], 0, 200));

// Saving several records at once, by ids and by filter.
fixtures();
$limited->post('phoneNumber/save', ['rows' => json_encode(['id' => [601, 602], 'city' => 'bulk'])]);
check('a change of several numbers that includes one of another group changes none', (int) scalar("SELECT COUNT(*) FROM pkg_phonenumber WHERE city = 'bulk'") === 0);
$bulk = $limited->post('phoneNumber/save', ['rows' => json_encode(['city' => 'filtered']), 'filter' => json_encode([['type' => 'string', 'comparison' => 'st', 'field' => 'number', 'value' => '5730']])]);
check('a change by filter reaches only the numbers of its clients', (string) scalar('SELECT city FROM pkg_phonenumber WHERE id = 602') !== 'filtered' && (string) scalar('SELECT city FROM pkg_phonenumber WHERE id = 601') === 'filtered', scalar('SELECT city FROM pkg_phonenumber WHERE id = 601') . '/' . scalar('SELECT city FROM pkg_phonenumber WHERE id = 602') . ' ' . substr($bulk['body'], 0, 300));

// Deleting.
fixtures();
$exists = function ($table, $id) { return (int) scalar("SELECT COUNT(*) FROM $table WHERE id = :id", [':id' => $id]) === 1; };
$limited->post('phoneNumber/destroy', ['rows' => json_encode(['id' => 602])]);
check('the limited administrator cannot delete a phone number of another group', $exists('pkg_phonenumber', 602));
$limited->post('phoneNumber/destroy', ['rows' => json_encode([['id' => 601], ['id' => 602]])]);
check('nor delete it together with one of its own', $exists('pkg_phonenumber', 602) && $exists('pkg_phonenumber', 601));
$limited->post('phoneNumber/destroy', ['filter' => json_encode([['type' => 'string', 'comparison' => 'st', 'field' => 'number', 'value' => '5730']])]);
check('a delete by filter does not reach the numbers of another group', $exists('pkg_phonenumber', 602));
check('and does delete the numbers of its own clients', ! $exists('pkg_phonenumber', 601));
$limited->post('campaign/destroy', ['rows' => json_encode(['id' => 72])]);
check('the limited administrator cannot delete a campaign of another group', $exists('pkg_campaign', 72));
$limited->post('phoneBook/destroy', ['rows' => json_encode(['id' => 62])]);
check('nor a phonebook of another group', $exists('pkg_phonebook', 62));

fixtures();
$limited->post('phoneNumber/destroy', ['rows' => json_encode(['id' => 601])]);
check('the limited administrator can delete a phone number of its own clients', ! $exists('pkg_phonenumber', 601));
$full->post('phoneNumber/destroy', ['rows' => json_encode(['id' => 602])]);
check('the full administrator can delete the phone number of any client', ! $exists('pkg_phonenumber', 602));

// Users.
fixtures();
$limited->post('user/save', ['rows' => json_encode(['id' => 52, 'lastname' => 'taken'])]);
check('the limited administrator cannot change a user of another group', (string) scalar('SELECT lastname FROM pkg_user WHERE id = 52') !== 'taken');
$limited->post('user/save', ['rows' => json_encode(['id' => 51, 'id_group' => 1])]);
check('nor make one of its clients an administrator', (int) scalar('SELECT id_group FROM pkg_user WHERE id = 51') === 3);
$limited->post('user/save', ['rows' => json_encode(['id' => 50, 'id_group' => 1])]);
check('nor move itself to the full administrators', (int) scalar('SELECT id_group FROM pkg_user WHERE id = 50') === 10);
$newUser = function ($username, $idGroup) {
    return ['rows' => json_encode(['id' => 0, 'username' => $username, 'password' => 'Planted-pass-1', 'id_group' => $idGroup, 'active' => 1, 'callingcard_pin' => 100000 + $idGroup * 7])];
};
$limited->post('user/save', $newUser('planted', 1));
$limited->post('user/save', $newUser('planted2', 11));
check('nor create a user outside its groups', (int) scalar("SELECT COUNT(*) FROM pkg_user WHERE username LIKE 'planted%'") === 0);
$saved = $limited->post('user/save', $newUser('newclient', 3));
check('the limited administrator can create a user in its own groups', (int) scalar("SELECT COUNT(*) FROM pkg_user WHERE username = 'newclient' AND id_group = 3") === 1, substr($saved['body'], 0, 300));
$limited->post('user/destroy', ['rows' => json_encode(['id' => 52])]);
check('nor delete a user of another group', $exists('pkg_user', 52));
$saved = $limited->post('user/save', ['rows' => json_encode(['id' => 51, 'lastname' => 'mine'])]);
check('the limited administrator can change a user of its own groups', (string) scalar('SELECT lastname FROM pkg_user WHERE id = 51') === 'mine', substr($saved['body'], 0, 300));

// The same limits for a session that never loaded the panel menu.
fixtures();
$direct = new Panel($base);
$direct->login('ladmin', PASSWORD, false);
$own = $direct->column('campaign/read', 'id');
check('a session that never loaded the menu lists no campaign of another group', ! in_array(72, $own), json_encode($own));
$direct->post('campaign/save', ['rows' => json_encode(['id' => 72, 'name' => 'taken'])]);
$direct->post('phoneNumber/destroy', ['rows' => json_encode(['id' => 602])]);
check('and cannot change or delete what belongs to another group', $name('pkg_campaign', 72) === 'camp72' && $exists('pkg_phonenumber', 602));

// A filter that names another table: the panel never sends one, and it was a way to write SQL.
fixtures();
$related = function ($table, $where) {
    return json_encode([['type' => 'list', 'field' => 'id', 'value' => 1, 'tableRelated' => $table, 'fieldSubSelect' => 'id', 'fieldWhere' => $where]]);
};
$numberColumns = json_encode([['header' => 'Number', 'dataIndex' => 'number'], ['header' => 'pb', 'dataIndex' => 'id_phonebook']]);
$export = $limited->get('phoneNumber/csv', ['columns' => $numberColumns, 'filter' => $related('pkg_phonenumber', '1 = 1) OR (1 = 1 OR 1')]);
check('a filter that names another table cannot widen what the limited administrator exports', strpos($export['body'], '573002220002') === false, substr($export['body'], 0, 200));
$export = $limited->get('phoneNumber/csv', ['columns' => $numberColumns, 'filter' => $related('pkg_phonenumber', '1 = 0) UNION SELECT/**/ username, password FROM pkg_user idPhonebook WHERE 1 = 1 OR (1')]);
check('nor read the accounts table through an export', strpos($export['body'], 'fulladmin') === false, substr($export['body'], 0, 200));
$export = $full->get('phoneNumber/csv', ['columns' => $numberColumns, 'filter' => $related('pkg_phonenumber', '1 = 0) UNION SELECT/**/ username, password FROM pkg_user idPhonebook WHERE 1 = 1 OR (1')]);
check('nor does it for any other user', strpos($export['body'], 'ladmin') === false, substr($export['body'], 0, 200));
$limited->post('phoneNumber/reprocesar', ['filter' => $related('pkg_phonenumber', '1 = 1)) OR ((1 = 1 OR 1')]);
check('nor reactivate numbers of another group', (int) scalar('SELECT status FROM pkg_phonenumber WHERE id = 602') === 2);
foreach ([[951, 51], [952, 52]] as $failed) {
    insert('pkg_cdr_failed', ['id' => $failed[0], 'id_user' => $failed[1], 'uniqueid' => '1700000009.' . $failed[0], 'calledstation' => '5730000000', 'src' => 'acltest']);
}
$failedCalls = $limited->get('callFailed/read', ['page' => 1, 'start' => 0, 'limit' => 25, 'filter' => $related('pkg_cdr_failed', '1 = 1) OR (1 = 1 OR 1')]);
check('nor list the failed calls of another group', ! in_array(952, array_column($failedCalls['json']['rows'] ?? [], 'id')), substr($failedCalls['body'], 0, 200));
$failedCalls = $limited->column('callFailed/read', 'id');
check('the limited administrator lists the failed calls of its clients', $failedCalls == [951], json_encode($failedCalls));
$picked = $full->column('phoneNumber/read', 'id', ['filter' => json_encode([['type' => 'list', 'field' => 'id', 'value' => [601]]])]);
check('a filter by a list of values still works', $picked == [601], json_encode($picked));
run("DELETE FROM pkg_log WHERE description LIKE '%SQL inject%'");
run("DELETE FROM pkg_firewall WHERE ip = '127.0.0.1'");

// Filters the way each version of the panel wrote them. One the server does not understand must stop a
// change: ignoring it turned "these numbers" into every number.
fixtures();
$numberStates = function () {
    return implode(',', db()->createCommand('SELECT CONCAT(id, ":", status) FROM pkg_phonenumber ORDER BY id')->queryColumn());
};
foreach ([[603, 61, 3], [604, 61, 0], [605, 62, 3]] as $extra) {
    insert('pkg_phonenumber', ['id' => $extra[0], 'id_phonebook' => $extra[1], 'number' => '57300000' . $extra[0], 'status' => $extra[2], 'try' => 1]);
}
$nested = function ($field, $data) {
    return json_encode([['field' => $field, 'data' => $data]]);
};
$answer = $full->post('phoneNumber/reprocesar', ['filter' => $nested('idPhonebook.name', ['type' => 'string', 'comparison' => 'ct', 'value' => 'pb61'])]);
check('a filter with its type inside "data" reactivates only what it names', $numberStates() === '601:1,602:2,603:3,604:0,605:3', $numberStates() . ' ' . substr($answer['body'], 0, 150));
fixtures();
insert('pkg_phonenumber', ['id' => 603, 'id_phonebook' => 61, 'number' => '57300000603', 'status' => 3, 'try' => 1]);
$before = $numberStates();
$unknown = json_encode([['field' => 'status', 'value' => [3]]]);
$full->post('phoneNumber/reprocesar', ['filter' => $unknown]);
check('a filter without a type reactivates nothing', $numberStates() === $before, $numberStates());
$full->post('phoneNumber/save', ['rows' => json_encode(['status' => 0]), 'filter' => $unknown]);
check('nor changes every number', $numberStates() === $before, $numberStates());
$full->post('phoneNumber/reprocesar', ['filter' => $nested('idPhonebook.name', ['type' => 'string', 'value' => 'pb61'])]);
check('nor does a text filter without an operator', $numberStates() === $before, $numberStates());
$full->post('phoneNumber/destroy', ['filter' => $unknown]);
check('nor deletes every number', $numberStates() === $before, $numberStates());
$full->post('phoneNumber/save', ['rows' => json_encode(['status' => 0]), 'filter' => $nested('status', ['type' => 'list', 'value' => [3]])]);
check('a change by filter touches only the filtered numbers', $numberStates() === '601:2,602:2,603:0', $numberStates());
$full->post('phoneNumber/destroy', ['filter' => $nested('status', ['type' => 'list', 'value' => [0]])]);
check('a delete by filter removes only the filtered numbers', $numberStates() === '601:2,602:2', $numberStates());

// Totals and other actions that work on a filter.
fixtures();
foreach ([[911, 51, 1], [912, 52, 100]] as $call) {
    insert('pkg_cdr', ['id' => $call[0], 'id_user' => $call[1], 'uniqueid' => '1700000008.' . $call[0], 'calledstation' => '5730000000', 'src' => 'acltest', 'sessionbill' => $call[2], 'buycost' => 0]);
}
$total = $limited->post('call/getTotal');
check('the limited administrator call total adds only the calls of its clients', (float) ($total['json']['sumsessionbill'] ?? -1) === 1.0, substr($total['body'], 0, 200));
$total = $full->post('call/getTotal');
check('the full administrator call total adds every call', (float) ($total['json']['sumsessionbill'] ?? -1) === 101.0, substr($total['body'], 0, 200));
foreach ([[921, 51], [922, 52]] as $callback) {
    insert('pkg_callback', ['id' => $callback[0], 'id_user' => $callback[1], 'id_did' => 0, 'status' => '3', 'num_attempt' => 5, 'sessiontime' => 0]);
}
$limited->post('callBack/reprocesar', ['filter' => json_encode([['type' => 'string', 'comparison' => 'eq', 'field' => 'status', 'value' => '3']])]);
check('the limited administrator cannot relaunch the callbacks of another group', (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 922') === 5);
check('and does relaunch those of its clients', (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 921') === 0);
run('UPDATE pkg_callback SET num_attempt = 5');
$client->post('callBack/reprocesar', ['filter' => json_encode([['type' => 'string', 'comparison' => 'eq', 'field' => 'status', 'value' => '3']])]);
check('a client cannot relaunch the callbacks of another client', (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 922') === 5);
// A reseller: its limit reaches the query as a join with the owner's account.
insert('pkg_user', ['id' => 56, 'id_user' => 1, 'id_group' => 2, 'username' => 'reseller', 'password' => PASSWORD, 'credit' => 0, 'active' => 1, 'callingcard_pin' => 100056]);
insert('pkg_user', ['id' => 57, 'id_user' => 56, 'id_group' => 3, 'username' => 'resold', 'password' => PASSWORD, 'credit' => 0, 'active' => 1, 'callingcard_pin' => 100057]);
insert('pkg_callback', ['id' => 923, 'id_user' => 57, 'id_did' => 0, 'status' => '3', 'num_attempt' => 5, 'sessiontime' => 0]);
$reseller = new Panel($base);
check('the reseller can log in', $reseller->login('reseller', PASSWORD));
$reseller->post('callBack/reprocesar', ['filter' => json_encode([['type' => 'string', 'comparison' => 'eq', 'field' => 'status', 'value' => '3']])]);
check('a reseller relaunches the callbacks of its own clients', (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 923') === 0);
check('and not those of the clients of others', (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 922') === 5 && (int) scalar('SELECT num_attempt FROM pkg_callback WHERE id = 921') === 5);
run('DELETE FROM pkg_callback WHERE id IN (921, 922, 923)');
run('DELETE FROM pkg_cdr');

// The groups are what limits it: a limited administrator may look at them, not change them.
fixtures();
$limited->post('groupUserGroup/save', ['rows' => json_encode(['id' => 10, 'id_group' => []])]);
check('the limited administrator cannot remove its own limit', (int) scalar('SELECT COUNT(*) FROM pkg_group_user_group WHERE id_group_user = 10') === 1);
$limited->post('groupUserGroup/save', ['rows' => json_encode(['id' => 10, 'id_group' => [3, 11]])]);
check('nor add a group to it', (int) scalar('SELECT COUNT(*) FROM pkg_group_user_group WHERE id_group_user = 10') === 1);
$limited->post('groupUser/save', ['rows' => json_encode(['id' => 11, 'name' => 'taken'])]);
$limited->post('groupUser/save', ['rows' => json_encode(['id' => 3, 'id_user_type' => 1])]);
check('nor change a group', $name('pkg_group_user', 11) === 'Clients B' && (int) scalar('SELECT id_user_type FROM pkg_group_user WHERE id = 3') === 3, $name('pkg_group_user', 11));
insert('pkg_group_user', ['id' => 13, 'name' => 'Empty group', 'id_user_type' => 3]);
$limited->post('groupUser/destroy', ['rows' => json_encode(['id' => 13])]);
check('nor delete one', $exists('pkg_group_user', 13));
$limited->post('groupUser/clone', ['id' => 1]);
check('nor copy one', (int) scalar('SELECT COUNT(*) FROM pkg_group_user WHERE id > 13') === 0);
$saved = $full->post('groupUser/save', ['rows' => json_encode(['id' => 11, 'name' => 'Clients B2'])]);
check('the full administrator can change a group', $name('pkg_group_user', 11) === 'Clients B2', substr($saved['body'], 0, 200));
$full->post('groupUser/destroy', ['rows' => json_encode(['id' => 13])]);
check('and delete one', ! $exists('pkg_group_user', 13));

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
run('ANALYZE TABLE pkg_cdr');
$calls = $limited->get('call/read', ['page' => 1, 'start' => 0, 'limit' => 25]);
check('the limited administrator lists only the calls of its clients', array_column($calls['json']['rows'] ?? [], 'id') == [901], substr($calls['body'], 0, 200));
check('and the total of that list counts only those calls', (int) ($calls['json']['count'] ?? -1) === 1, json_encode($calls['json']['count'] ?? null));
$calls = $full->get('call/read', ['page' => 1, 'start' => 0, 'limit' => 25]);
check('the full administrator lists the calls of every client', count($calls['json']['rows'] ?? []) === 2, substr($calls['body'], 0, 200));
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

// The limit on recordings holds for a session that never loaded the panel menu.
$download = $direct->get('call/downloadRecord', ['id' => 902]);
check('a session without the panel menu cannot download a recording of another group', strpos($download['body'], 'AUDIO-OF-CLIENT-B') === false, substr($download['body'], 0, 120));
$entries = $tarEntries($direct->get('call/downloadRecord', $byCaller)['body']);
check('nor get it inside an archive', $entries === ['sip-573001110001.1700000000.5.gsm'], json_encode($entries));

// Accounts whose name has other characters, and call ids that carry a server name.
addUser(54, 'cli+1', 3, false);
addCall(904, 54, 'pbx.example.com-1700000002.9', '573001110009');
addRecording('cli+1', 'sip-573001110009.pbx.example.com-1700000002.9.gsm', 'AUDIO-OF-CLI-PLUS');
$download = $full->get('call/downloadRecord', ['id' => 904]);
check('recordings of accounts with other characters and named servers are still found', $download['body'] === 'AUDIO-OF-CLI-PLUS', substr($download['body'], 0, 120));
removeTree('/var/spool/asterisk/monitor/cli+1');

// A recording kept on another Asterisk server is fetched, delivered and not kept in the web folder.
$remotePort   = freePort();
$remoteRouter = sys_get_temp_dir() . '/acltest_remote_' . getmypid() . '.php';
file_put_contents($remoteRouter, '<?php if (strpos($_SERVER["REQUEST_URI"], "/mbilling/record.php") === 0 && ($_GET["id"] ?? "") === "1700000001.7") { echo "AUDIO-FROM-REMOTE-SERVER"; } elseif (($_GET["id"] ?? "") === "1700000001.8") { echo "Audio no found"; } else { http_response_code(404); }');
register_shutdown_function('unlink', $remoteRouter);
startServer('127.0.0.2:' . $remotePort, sys_get_temp_dir(), $remoteRouter);
insert('pkg_servers', ['id' => 900, 'name' => 'acl-test-remote', 'host' => '127.0.0.2:' . $remotePort, 'password' => 'x', 'port' => '5038', 'description' => 'test', 'type' => 'asterisk', 'status' => 1]);
addCall(903, 51, '1700000001.7', '573001110001', 900);
$download = $full->get('call/downloadRecord', ['id' => 903]);
check('a recording kept on another server is fetched and delivered', $download['body'] === 'AUDIO-FROM-REMOTE-SERVER', $download['body']);
check('the fetched copy is not left on the server', $recordingLeftovers() === [], json_encode($recordingLeftovers()));

// Servers that still run the old record.php answer 200 with a text when there is no file.
addCall(905, 51, '1700000001.8', '573001110001', 900);
$download = $full->get('call/downloadRecord', ['id' => 905]);
check('the "no audio" answer of another server is not delivered as a recording', $download['body'] !== 'Audio no found', substr($download['body'], 0, 120));

// record.php, the page other servers ask for a recording.
$recordUrl = preg_replace('#index\.php/?$#', '', $base) . 'record.php';
$fetch     = function (array $params) use ($recordUrl) {
    $curl = curl_init($recordUrl . '?' . http_build_query($params));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 30]);
    $body = (string) curl_exec($curl);
    $code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    return ['code' => $code, 'body' => $body];
};
removeTree('/var/spool/asterisk/monitor/clienta');
addRecording('clienta', 'sip-573001110001.1700000000.50.gsm', 'LONGER-ID');
$answer = $fetch(['u' => 'clienta', 'id' => '1700000000.5']);
check('record.php does not answer with the recording of a longer call id', strpos($answer['body'], 'LONGER-ID') === false, $answer['body']);
check('and says "not found" with a 404', $answer['code'] === 404, (string) $answer['code']);
$answer = $fetch(['u' => 'clienta', 'id' => '1700000000.50']);
check('record.php answers with the recording of the exact call id', $answer['body'] === 'LONGER-ID' && $answer['code'] === 200, $answer['code'] . ' ' . $answer['body']);
$planted = '/tmp/mbpw'; // short: an account name holds 20 characters
insert('pkg_user', ['id' => 55, 'id_user' => 1, 'id_group' => 3, 'username' => 'x;touch ' . $planted . ';', 'password' => PASSWORD, 'credit' => 0, 'active' => 1, 'callingcard_pin' => 100055]);
$fetch(['u' => 'x;touch ' . $planted . ';', 'id' => '1700000000.1']);
check('an account name cannot run commands through record.php', ! file_exists($planted));
@unlink($planted);

removeTree('/var/spool/asterisk/monitor/clienta');
removeTree('/var/spool/asterisk/monitor/clientb');
array_map('unlink', $recordingLeftovers());
run("DELETE FROM pkg_servers WHERE name = 'acl-test-remote'");
run('DELETE FROM pkg_cdr');

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
