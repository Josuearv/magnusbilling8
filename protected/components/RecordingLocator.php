<?php
/**
 * Finds the recording of a call on this server.
 *
 * Recordings are written as "<name>.<uniqueid>.<format>" in a folder named after the
 * account (see Magnus::startRecordCall). The uniqueid has to match whole: "T.5" is not
 * "T.50". Only the folder of the call's own user is searched, plus the places that
 * belong to no user in particular; the folders of other users are never read.
 */
class RecordingLocator
{
    public static $roots = ['/var/spool/asterisk/monitor', '/usr/local/src/magnus/monitor'];

    public static function isValidUniqueid($uniqueid)
    {
        return is_string($uniqueid) && preg_match('/^[A-Za-z0-9_-]+(\.[0-9]+)+$/', $uniqueid) === 1;
    }

    /**
     * @return string|null Path of the recording, or null when there is none
     */
    public static function find($username, $uniqueid, array $roots = null)
    {
        $uniqueid = trim((string) $uniqueid);
        $username = trim((string) $username);
        if (! self::isValidUniqueid($uniqueid)) {
            return null;
        }
        $roots = $roots === null ? self::$roots : $roots;

        $dirs = [];
        if (preg_match('/^[A-Za-z0-9_@.-]+$/', $username) && strpos($username, '..') === false && $username !== '.') {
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
        foreach ($roots as $root) {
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
