<?php
// Page another MagnusBilling server asks for the recording of a call kept on this one.
require __DIR__ . '/protected/components/RecordingLocator.php';

$user     = isset($_GET['u']) && is_string($_GET['u']) ? $_GET['u'] : '';
$uniqueid = isset($_GET['id']) && is_string($_GET['id']) ? $_GET['id'] : '';
if ( ! preg_match('/^[0-9]{10}\.[0-9]{1,}$/', $uniqueid)) {
    http_response_code(400);
    exit('uniqueid invalid');
}
$configFile = '/etc/asterisk/res_config_mysql.conf';
$array      = parse_ini_file($configFile);
try {
    $conn = new PDO('mysql:host=' . $array['dbhost'] . ';dbname=' . $array['dbname'], $array['dbuser'], $array['dbpass']);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    exit;
}
$sql     = "SELECT username FROM pkg_user WHERE username = :key";
$command = $conn->prepare($sql);
$command->bindValue(":key", $user, PDO::PARAM_STR);
$command->execute();
$result = $command->fetchAll(PDO::FETCH_OBJ);
if ( ! isset($result[0]->username)) {
    http_response_code(404);
    exit('User not found');
}
// The folder is read from PHP, never through a shell: the account name is not trusted.
$file = RecordingLocator::find($result[0]->username, $uniqueid, ['/var/spool/asterisk/monitor'], false);
if ($file !== null) {
    header("Cache-Control: public");
    header("Content-Description: File Transfer");
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_.+@-]/', '_', basename($file)) . '"');
    header("Content-Type: audio/x-gsm");
    header("Content-Transfer-Encoding: binary");
    readfile($file);
} else {
    http_response_code(404);
    exit('Audio no found');
}
