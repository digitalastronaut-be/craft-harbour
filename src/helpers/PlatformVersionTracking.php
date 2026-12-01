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

use digitalastronaut\craftharbour\Harbour;

/**
 * Class PlatformVersionTracking
 *
 * The two values `Settings::$phpVersionTracking`/`$mysqlVersionTracking`
 * can hold — how urgently `MonitorsController::actionPlatform()`'s own
 * "Platform" table badge should treat a PHP/database update that isn't
 * on the currently-installed release line. Unlike Composer/npm packages
 * (always worth following to latest) or Craft/plugins (release-tagged
 * critical, see `Harbour::SUPPORTED_BOUY_API_VERSIONS`'s own sibling
 * docs), most hosting providers constrain PHP and the database engine
 * independently and often lag a full major/minor line behind — nagging
 * about a newer line nobody can actually install yet just trains admins
 * to ignore this column.
 *
 * Deliberately has no bearing on vulnerability reporting: a critical CVE
 * against the *currently installed* version is a different signal
 * entirely (see `PollingService::computeNeedsAttention()`) and is never
 * suppressed by either setting — only the "is a newer line available"
 * badge is.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class PlatformVersionTracking {
    /**
     * Only ever diff the installed version against `latestPatchVersion`
     * (the newest release on the *same* major.minor line, see Bouy's
     * `PlatformService::endOfLifeInfo()`) — a newer major/minor line
     * never shows as "needs an update", only a same-line patch does.
     * The default: most hosts make a new PHP/database major/minor
     * available long after it's released, if ever.
     */
    public const string PATCH = 'patch';

    /**
     * Diff against `latestVersion` (the newest release overall, any
     * line) — same behavior every other update badge in this plugin
     * already has.
     */
    public const string LATEST = 'latest';

    /**
     * @return string[]
     */
    public static function handles(): array {
        return [self::PATCH, self::LATEST];
    }

    /**
     * @param string $tracking One of {@see handles()}.
     * @return string
     */
    public static function label(string $tracking): string {
        return match ($tracking) {
            self::LATEST => Craft::t('harbour', 'Follow the latest version'),
            default => Craft::t('harbour', 'Patches only'),
        };
    }

    /**
     * Option list for a `forms.selectField()` — see `_settings.twig`.
     *
     * @return array<string, string>
     */
    public static function options(): array {
        $options = [];

        foreach (self::handles() as $tracking) {
            $options[$tracking] = self::label($tracking);
        }

        return $options;
    }

    /**
     * Which of a platform component's two "newer version" fields its
     * update badge should actually diff the installed version against —
     * the whole effect of `Settings::$phpVersionTracking`/
     * `$mysqlVersionTracking` lives here. `LATEST` picks `latestVersion`
     * (the newest release overall, any line), `PATCH` (the default)
     * picks `latestPatchVersion` (the newest release on the *same*
     * major.minor line, see Bouy's `PlatformService::endOfLifeInfo()`)
     * instead, so a newer major/minor line most hosting providers won't
     * offer for a long time, if ever, never shows as "needs an update" —
     * only an actual same-line patch does.
     *
     * Shared by `MonitorsController::actionPlatform()`'s own "Platform"
     * table and `DigestService::platformUpdates()` — one source of truth
     * for which version counts as "latest" rather than each
     * re-implementing the same per-product settings lookup.
     *
     * @param array{product: string, latestVersion: string|null, latestPatchVersion?: string|null} $component
     * @return string|null
     */
    public static function latestVersionToCompare(array $component): ?string {
        $settings = Harbour::getInstance()->getSettings();
        $tracking = $component['product'] === 'php' ? $settings->phpVersionTracking : $settings->mysqlVersionTracking;

        return $tracking === self::LATEST
            ? $component['latestVersion']
            : ($component['latestPatchVersion'] ?? null);
    }
}
