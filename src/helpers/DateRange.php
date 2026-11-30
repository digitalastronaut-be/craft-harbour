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

use Carbon\Carbon;

/**
 * Class DateRange
 *
 * Resolves a `Craft.ui.createDateRangePicker()` handle (+ optional custom
 * bounds) to a concrete `[start, end]` pair. Ported from — not imported
 * from — `qr-payments`' `DateRangeTrait` (same `RANGE_*` handles, same
 * `resolveDateRange()` shape): Harbour doesn't depend on that plugin, the
 * same call this codebase already made for duplicating
 * `ResponseTimeService::LEG_BIN_EDGES_MS` between Bouy and Harbour rather
 * than sharing it. Shaped as a static resolver rather than a mixin trait with
 * public properties — qr-payments' widgets persist `$dateRange`/
 * `$startDate`/`$endDate` as settings, but here they're just request
 * params on every call, with no settings model to hang them off of.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class DateRange {
    public const string RANGE_ALL = 'all';
    public const string RANGE_TODAY = 'today';
    public const string RANGE_THIS_WEEK = 'thisWeek';
    public const string RANGE_THIS_MONTH = 'thisMonth';
    public const string RANGE_THIS_YEAR = 'thisYear';
    public const string RANGE_PAST_7_DAYS = 'past7Days';
    public const string RANGE_PAST_30_DAYS = 'past30Days';
    public const string RANGE_PAST_90_DAYS = 'past90Days';
    public const string RANGE_PAST_YEAR = 'pastYear';
    public const string RANGE_CUSTOM = 'custom';

    /**
     * How far back `RANGE_ALL` reaches — Bouy has no "everything you've
     * got" mode (its range endpoint always needs a concrete start), and
     * there's no way to ask it when a monitor's data actually began, so
     * this picks a generous fixed horizon instead. Harmless if it
     * overshoots: Bouy just zero-fills the days before any data exists,
     * same as any other quiet day.
     */
    private const ALL_YEARS = 5;

    /**
     * @return string[]
     */
    public static function handles(): array {
        return [
            self::RANGE_ALL,
            self::RANGE_TODAY,
            self::RANGE_THIS_WEEK,
            self::RANGE_THIS_MONTH,
            self::RANGE_THIS_YEAR,
            self::RANGE_PAST_7_DAYS,
            self::RANGE_PAST_30_DAYS,
            self::RANGE_PAST_90_DAYS,
            self::RANGE_PAST_YEAR,
            self::RANGE_CUSTOM,
        ];
    }

    /**
     * @param string $dateRange One of `self::handles()`.
     * @param string|null $startDate Only read for `RANGE_CUSTOM` (`Y-m-d`).
     * @param string|null $endDate Only read for `RANGE_CUSTOM` (`Y-m-d`).
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function resolve(string $dateRange, ?string $startDate = null, ?string $endDate = null): array {
        $now = Carbon::now('UTC');
        $tomorrow = $now->copy()->addDay()->startOfDay();

        return match ($dateRange) {
            self::RANGE_TODAY => [$now->copy()->startOfDay(), $tomorrow],
            self::RANGE_THIS_WEEK => [$now->copy()->startOfWeek(), $tomorrow],
            self::RANGE_THIS_MONTH => [$now->copy()->startOfMonth(), $tomorrow],
            self::RANGE_THIS_YEAR => [$now->copy()->startOfYear(), $tomorrow],
            self::RANGE_PAST_7_DAYS => [$now->copy()->subDays(7), $now],
            self::RANGE_PAST_30_DAYS => [$now->copy()->subDays(30), $now],
            self::RANGE_PAST_90_DAYS => [$now->copy()->subDays(90), $now],
            self::RANGE_PAST_YEAR => [$now->copy()->subYear(), $now],
            self::RANGE_CUSTOM => [
                $startDate !== null && $startDate !== '' ? Carbon::parse($startDate, 'UTC')->startOfDay() : $now->copy()->subYear(),
                $endDate !== null && $endDate !== '' ? Carbon::parse($endDate, 'UTC')->addDay()->startOfDay() : $now,
            ],
            default => [$now->copy()->subYears(self::ALL_YEARS), $now],
        };
    }
}
