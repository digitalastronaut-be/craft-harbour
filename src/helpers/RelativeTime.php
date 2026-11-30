<?php
/**
 * Harbour plugin for Craft CMS
 *
 * Central monitoring dashboard that polls every connected Bouy-equipped
 * Craft site for its version numbers, error logs, and response times.
 *
 * @link      https://digitalastronaut.be
 * @copyright Copyright (c) 2026 Digitalastronaut
 */

namespace digitalastronaut\craftharbour\helpers;

use Craft;
use craft\helpers\DateTimeHelper;

use Carbon\Carbon;

/**
 * Class RelativeTime
 *
 * Shared "compact time ago" formatting — used by `MonitorsController`'s
 * own "Error monitoring" table (`relativeIncidentTime()`) and by
 * `DigestService` (the daily digest's "First seen" column), so the CP
 * and the email agree on what "human format" means rather than the
 * email inventing its own.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class RelativeTime {
    /**
     * E.g. `4min ago`/`2y ago` rather than Carbon's own `diffForHumans()`
     * default of `4 minutes ago`/`2 years ago` — `min` (not Carbon's
     * short-syntax `m`) specifically so it never reads as an
     * abbreviation for "months" alongside `mo`.
     *
     * @param string|null $value Any string `DateTimeHelper::toDateTime()` accepts, e.g. an ISO 8601 timestamp.
     * @return string Blank for `null` or an unparseable value, same as `relativeIncidentTime()` always treated both.
     */
    public static function ago(?string $value): string {
        if ($value === null) return '';

        $date = DateTimeHelper::toDateTime($value);

        if ($date === false) return '';

        $carbon = Carbon::instance($date);
        $seconds = $carbon->diffInSeconds();

        [$amount, $unit] = match (true) {
            $seconds < 60 => [$seconds, 's'],
            $seconds < 3600 => [$carbon->diffInMinutes(), 'min'],
            $seconds < 86400 => [$carbon->diffInHours(), 'h'],
            $seconds < 2592000 => [$carbon->diffInDays(), 'd'],
            $seconds < 31536000 => [$carbon->diffInMonths(), 'mo'],
            default => [$carbon->diffInYears(), 'y'],
        };

        return Craft::t('harbour', '{amount}{unit} ago', ['amount' => $amount, 'unit' => $unit]);
    }
}
