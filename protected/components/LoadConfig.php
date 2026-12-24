<?php
/**
 * =======================================
 * ###################################
 * MagnusBilling
 *
 * @package MagnusBilling
 * @author Adilson Leffa Magnus.
 * @copyright Copyright (C) 2005 - 2023 MagnusSolution. All rights reserved.
 * ###################################
 *
 * This software is released under the terms of the GNU Lesser General Public License v2.1
 * A copy of which is available from http://www.gnu.org/copyleft/lesser.html
 *
 * Please submit bug reports, patches, etc to https://github.com/magnusbilling/mbilling/issues
 * =======================================
 * Magnusbilling.com <info@magnusbilling.com>
 *
 */
class Loadconfig
{
    private static $pinnedTimezone     = null;
    private static $configuredTimezone = null;

    /**
     * Keeps PHP and the MariaDB session in $timezone until it is released with null,
     * even if getConfig() runs again in between. Without a timezone it goes back to
     * the one configured for the system.
     */
    public static function pinTimezone($timezone)
    {
        self::$pinnedTimezone = (is_string($timezone) && trim($timezone) !== '') ? trim($timezone) : null;

        return self::syncSystemTimezone(self::$pinnedTimezone ?: self::$configuredTimezone);
    }

    /**
     * Name of the timezone the system works in when no campaign timezone is pinned.
     * It does not change PHP or the MariaDB session.
     */
    public static function systemTimezone()
    {
        $valid = timezone_identifiers_list();
        foreach (self::timezoneCandidates(self::$configuredTimezone) as $tz) {
            if ($tz !== '' && in_array($tz, $valid, true)) {
                return $tz;
            }
        }

        return @date_default_timezone_get();
    }

    private static function timezoneCandidates($preferredTz)
    {
        $candidates = [];
        if (! empty($preferredTz) && is_string($preferredTz)) {
            $candidates[] = trim($preferredTz);
        }
        if (is_readable('/etc/timezone')) {
            $etcTz = trim((string) @file_get_contents('/etc/timezone'));
            if ($etcTz !== '') {
                $candidates[] = $etcTz;
            }
        }
        if (is_link('/etc/localtime')) {
            $linkTarget = @readlink('/etc/localtime');
            if ($linkTarget && preg_match('#zoneinfo/(.+)$#', $linkTarget, $m)) {
                $candidates[] = trim($m[1]);
            }
        }

        return $candidates;
    }

    public static function syncSystemTimezone($preferredTz = null)
    {
        $validTimezones = timezone_identifiers_list();
        foreach (self::timezoneCandidates($preferredTz) as $tz) {
            if ($tz !== '' && in_array($tz, $validTimezones, true)) {
                @date_default_timezone_set($tz);
                try {
                    $dtz         = new DateTimeZone($tz);
                    $offsetSec   = $dtz->getOffset(new DateTime('now', new DateTimeZone('UTC')));
                    $sign        = $offsetSec >= 0 ? '+' : '-';
                    $absSec      = abs($offsetSec);
                    $hours       = (int) floor($absSec / 3600);
                    $mins        = (int) floor(($absSec % 3600) / 60);
                    $mysqlOffset = sprintf('%s%02d:%02d', $sign, $hours, $mins);
                    Yii::app()->db->createCommand('SET time_zone = :tz')
                        ->bindValue(':tz', $mysqlOffset, PDO::PARAM_STR)
                        ->execute();
                } catch (Exception $e) {
                }
                return $tz;
            }
        }

        return @date_default_timezone_get();
    }

    public static function getConfig()
    {
        $modelConfiguration = Configuration::model()->findAll();

        $config = [];
        foreach ($modelConfiguration as $conf) {
            $config[$conf->config_group_title][$conf->config_key] = $conf->config_value;
        }

        $configuredTz             = $config['global']['timezone'] ?? null;
        self::$configuredTimezone = $configuredTz;
        self::syncSystemTimezone(self::$pinnedTimezone ?: $configuredTz);

        return $config;
    }
}
