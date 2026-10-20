<?php
/**
 * PrestaShop stores dates in the shop's time zone; Hellotext reads them in UTC.
 *
 * @license Hellotext Module License (see LICENSE)
 */
class HellotextTime
{
    const FORMAT = 'Y-m-d H:i:s';

    /** A shop date ('Y-m-d H:i:s' in the shop's zone) in UTC, or null for an empty date. */
    public static function toUtc($date, $timezone)
    {
        if (!$date || strpos($date, '0000-00-00') === 0) {
            return null;
        }

        $time = DateTime::createFromFormat(self::FORMAT, $date, new DateTimeZone($timezone ?: 'UTC'));
        if (!$time) {
            return null;
        }

        return $time->setTimezone(new DateTimeZone('UTC'))->format(self::FORMAT);
    }

    /** A UTC date from Hellotext in the shop's zone, to compare with stored dates. Null when malformed. */
    public static function fromUtc($date, $timezone)
    {
        if (!is_string($date) || !preg_match('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\z/', $date)) {
            return null;
        }

        $time = DateTime::createFromFormat(self::FORMAT, $date, new DateTimeZone('UTC'));

        return $time ? $time->setTimezone(new DateTimeZone($timezone ?: 'UTC'))->format(self::FORMAT) : null;
    }

    /** The latest of several UTC dates (nulls ignored). */
    public static function latest(array $dates)
    {
        $dates = array_filter($dates);
        sort($dates);

        return $dates ? end($dates) : null;
    }
}
