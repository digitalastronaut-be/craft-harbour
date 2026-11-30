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

use digitalastronaut\craftharbour\Harbour;

/**
 * Class ApiCompatibility
 *
 * Whether a polled Bouy's `bouy.apiVersion` (see Bouy's `StatusService::
 * getReport()`) is one this Harbour's parsing code actually understands —
 * see `Harbour::SUPPORTED_BOUY_API_VERSIONS` and `contracts/bouy-harbour/`
 * at the repo root for the versioning policy this checks against.
 * `PollingService::poll()` is the one caller: a report whose version isn't
 * supported gets `Monitor::STATUS_INCOMPATIBLE` instead of having its
 * (untrustworthy) shape parsed and rendered.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class ApiCompatibility {
    /**
     * `null` means the report came from a Bouy old enough to predate the
     * `bouy.apiVersion` field entirely (or a report that failed to decode at
     * all) — never supported, since there's no version to even compare: a
     * pre-versioning Bouy's shape is exactly what this whole mechanism
     * exists to stop Harbour from guessing at.
     *
     * Exact string match against `Harbour::SUPPORTED_BOUY_API_VERSIONS`,
     * not a semver range check — a Bouy on `1.1.0` isn't treated as
     * compatible just because `1.0.0` is listed. Sub-generation bumps
     * (`Bouy::API_VERSION`'s own `y`/`z`) only mean "no breaking change
     * *within* that generation"; Harbour still has to list the exact
     * string it's been taught to parse.
     *
     * @param string|null $apiVersion `$report['bouy']['apiVersion'] ?? null`.
     * @return bool
     */
    public static function isSupported(?string $apiVersion): bool {
        if ($apiVersion === null) return false;

        return in_array($apiVersion, Harbour::SUPPORTED_BOUY_API_VERSIONS, true);
    }

    /**
     * The `lastError` message `PollingService::poll()` writes for an
     * unsupported version — also what `MonitorsController::actionTestConnection()`'s
     * existing error-flash path surfaces unchanged, since it just reads
     * whatever `poll()` returns as `error`. Kept to one short line (shows
     * up truncated in CP table cells and the daily digest email alike) —
     * e.g. `Incompatible version: 1.0.0. Harbour supports: [2.0.0 - 4.0.0].`
     *
     * @param string|null $apiVersion
     * @return string
     */
    public static function incompatibleMessage(?string $apiVersion): string {
        $reported = $apiVersion ?? 'none (pre-versioning Bouy)';

        return "Incompatible version: {$reported}. Harbour supports: " . self::supportedRangeLabel() . '.';
    }

    /**
     * `Harbour::SUPPORTED_BOUY_API_VERSIONS`, formatted as `[only]` for a
     * single entry or `[lowest - highest]` for several — the overlap-
     * window case that constant's own docblock describes. Purely a
     * display shorthand for {@see incompatibleMessage()}: `isSupported()`
     * still matches each listed string exactly, never "anything in this
     * range."
     *
     * @return string
     */
    private static function supportedRangeLabel(): string {
        $versions = Harbour::SUPPORTED_BOUY_API_VERSIONS;
        sort($versions, SORT_NATURAL);

        if (count($versions) <= 1) {
            return '[' . ($versions[0] ?? '') . ']';
        }

        return '[' . $versions[0] . ' - ' . end($versions) . ']';
    }
}
