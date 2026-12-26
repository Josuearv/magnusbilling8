<?php
/**
 * Regression test for the CSV import SQL builder (no database needed).
 *
 * Run: php script/test-csv-import-sql.php
 *
 * It loads the real CSVInterpreter and CSVActiveRecorder with a stubbed
 * Yii::app()->db that records the SQL instead of executing it, and checks
 * that nothing taken from the uploaded file or the request reaches the
 * LOAD DATA statement unescaped.
 */

class CDBException extends Exception
{
}

class CLogger
{
    const LEVEL_INFO = 'info';
}

class FakeCommand
{
    public function execute()
    {
        return 1;
    }
}

class FakeDb
{
    public $sql = [];

    public function createCommand($sql)
    {
        $this->sql[] = $sql;
        return new FakeCommand();
    }
}

class FakeApp
{
    public $db;
}

class Yii
{
    private static $app;

    public static function app()
    {
        if (self::$app === null) {
            self::$app     = new FakeApp();
            self::$app->db = new FakeDb();
        }
        return self::$app;
    }

    public static function t($category, $message)
    {
        return $message;
    }

    public static function log($message, $level = null)
    {
    }
}

class FakePhoneNumber
{
    public function getAttributes()
    {
        return ['id' => null, 'id_phonebook' => null, 'number' => null, 'name' => null, 'status' => null];
    }

    public function tableName()
    {
        return 'pkg_phonenumber';
    }

    public function rules()
    {
        return [['number', 'required']];
    }
}

require __DIR__ . '/../protected/components/CSVInterpreter.php';
require __DIR__ . '/../protected/components/CSVActiveRecorder.php';

function buildImportSql($csvContent, $delimiter)
{
    $file = tempnam(sys_get_temp_dir(), 'csvtest');
    file_put_contents($file, $csvContent);

    Yii::app()->db->sql = [];
    $interpreter        = new CSVInterpreter($file, $delimiter);
    $recorder           = new CSVActiveRecorder(
        $interpreter->toArray(),
        new FakePhoneNumber(),
        [['key' => 'id_phonebook', 'value' => 7]]
    );
    $recorder->save();
    unlink($file);

    $sql = Yii::app()->db->sql[0] ?? '';
    return str_replace($file, '<file>', $sql);
}

$failures = 0;
function check($name, $condition, $detail)
{
    global $failures;
    if ($condition) {
        echo "ok   - $name\n";
        return;
    }
    $failures++;
    echo "FAIL - $name\n       $detail\n";
}

// 1. A header cell must never be copied into the statement.
$sql = buildImportSql(
    "number;x) SET number=(SELECT password FROM pkg_user WHERE id=1), id_phonebook=7 #\n573001112233;a\n",
    ';'
);
check(
    'malicious header text does not reach the SQL',
    $sql !== '' && stripos($sql, 'SELECT password') === false && strpos($sql, 'pkg_user') === false,
    $sql
);
check(
    'file columns are read into generated variables only',
    preg_match('/IGNORE 1 LINES \((@c\d+)(,@c\d+)*\) SET /', $sql) === 1,
    $sql
);

// 2. A legitimate file still maps its columns to the model attributes.
$sql = buildImportSql("number;name\n573001112233;Ana\n", ';');
check(
    'known columns are assigned from their own position',
    strpos($sql, '(@c0,@c1) SET `number` = @c0, `name` = @c1, `id_phonebook` = "7"') !== false,
    $sql
);

// 3. Unknown columns are read but never assigned.
$sql = buildImportSql("city,number\nBogota,573001112233\n", ',');
check(
    'unknown columns are skipped',
    strpos($sql, '(@c0,@c1) SET `number` = @c1, `id_phonebook` = "7"') !== false,
    $sql
);

// 4. The delimiter sent by the client must not be able to close the string.
$sql = buildImportSql("number,name\n573001112233,Ana\n", "' INTO TABLE pkg_user #");
check(
    'a delimiter outside the allowed list falls back to detection',
    strpos($sql, "FIELDS TERMINATED BY ','") !== false && strpos($sql, 'pkg_user') === false,
    $sql
);

// 5. The allowed delimiters keep working.
$sql = buildImportSql("number\tname\n573001112233\tAna\n", "\t");
check(
    'tab delimiter is written as an escape sequence',
    strpos($sql, "FIELDS TERMINATED BY '\\t'") !== false,
    $sql
);

echo $failures === 0 ? "\nAll checks passed\n" : "\n$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
