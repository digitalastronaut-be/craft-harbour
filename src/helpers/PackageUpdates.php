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

use craft\helpers\App;

/**
 * Class PackageUpdates
 *
 * Shared "classify the jump between two version strings" logic — used
 * by `MonitorsController` (the Software tab's per-package/per-platform-
 * component status badges) and `DigestService` (the daily digest's own
 * per-package update breakdown), so the two can't drift apart.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class PackageUpdates {
    /**
     * Bouy's own `PackagesService::isOutdatedDirect()` already computes
     * this once, server-side, before ever reaching Harbour — but that
     * result isn't part of the wire payload, only the raw `version`/
     * `latestVersion` it was computed from, so it's redone here. Harbour
     * and Bouy only ever talk over HTTP (see `PollingService`), never
     * share PHP code.
     *
     * @param array{direct?: bool, version: string, latestVersion?: string|null} $package
     * @return bool
     */
    public static function isOutdatedDirect(array $package): bool {
        if (empty($package['direct']) || ($package['latestVersion'] ?? null) === null) return false;

        return version_compare($package['latestVersion'], $package['version'], '>');
    }

    /**
     * Whether the jump from `$installed` to `$latest` is a major, minor,
     * or patch bump, compared the usual semver way (first differing
     * segment wins) — same classification every consumer uses, regardless
     * of whether `$latest` came from Craft's own update feed (plugins/
     * Craft core) or a plain Packagist/npm registry lookup (everything
     * else); see `Bouy\PackagesService::refresh()` for which one wins
     * per package.
     *
     * Returns a plain, untranslated identifier (`'major'`/`'minor'`/
     * `'patch'`) rather than a display label, so callers can stay
     * locale-independent when picking a badge color — see
     * `MonitorsController::packageUpdateKindLabel()` for the translated
     * text.
     *
     * @param string $installed
     * @param string $latest
     * @return string|null
     */
    public static function kind(string $installed, string $latest): ?string {
        $installed = App::normalizeVersion($installed);
        $latest = App::normalizeVersion($latest);

        if ($installed === '' || $latest === '') return null;

        $installedParts = explode('.', $installed);
        $latestParts = explode('.', $latest);

        if ((int) ($latestParts[0] ?? 0) !== (int) ($installedParts[0] ?? 0)) {
            return 'major';
        }

        if ((int) ($latestParts[1] ?? 0) !== (int) ($installedParts[1] ?? 0)) {
            return 'minor';
        }

        return 'patch';
    }
}
