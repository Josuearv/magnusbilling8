<?php
/**
 * Finds the recording of a call on this server.
 *
 * Recordings are written as "<name>.<uniqueid>.<format>" in a folder named after the
 * account (see Magnus::startRecordCall). The uniqueid has to match whole: "T.5" is not
 * "T.50". Only the folder of the call's own user is searched, plus the places that
 * belong to no user in particular; the folders of other users are never read. If an account
 * is renamed, its folder has to be renamed with it.
 */
class RecordingLocator
{
    public static $roots = ['/var/spool/asterisk/monitor', '/usr/local/src/magnus/monitor'];

    public static function isValidUniqueid($uniqueid)
    {
        // "<seconds>.<counter>", optionally preceded by the Asterisk system name. No path separators or blanks.
        return is_string($uniqueid) && strlen($uniqueid) <= 150 && preg_match('/^[^\/\\\\\x00-\x20]*[0-9]\.[0-9]+$/', $uniqueid) === 1;
    }

    /**
     * @param bool $shared Also look in the places that belong to no user (the "default" folder and the root)
     * @return string|null Path of the recording, or null when there is none
     */
    public static function find($username, $uniqueid, array $roots = null, $shared = true)
    {
        $uniqueid = (string) $uniqueid;
        $username = (string) $username;
        if (! self::isValidUniqueid($uniqueid)) {
            return null;
        }
        $roots = $roots === null ? self::$roots : $roots;

        $dirs = [];
        // Any account name is a folder name as long as it cannot leave the recordings folder.
        if ($username !== '' && $username !== '.' && $username !== '..' && strpbrk($username, "/\\\0") === false) {
            foreach ($roots as $root) {
                $own    = $root . '/' . $username;
                $dirs[] = $own;
                foreach (@scandir($own) ?: [] as $entry) {
                    if ($entry !== '.' && $entry !== '..' && is_dir($own . '/' . $entry)) {
                        $dirs[] = $own . '/' . $entry;
                    }
                }
            }
        }
        // Calls recorded without an account, and files stored without a folder.
        foreach ($shared ? $roots : [] as $root) {
            $dirs[] = $root . '/default';
            $dirs[] = $root;
        }

        $needle = '.' . $uniqueid . '.';
        foreach (array_unique($dirs) as $dir) {
            foreach (@scandir($dir) ?: [] as $entry) {
                $path = $dir . '/' . $entry;
                if (strpos($entry, $needle) !== false && is_file($path) && is_readable($path) && filesize($path) > 0) {
                    return $path;
                }
            }
        }

        return null;
    }
}
