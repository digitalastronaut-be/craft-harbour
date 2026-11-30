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
use craft\helpers\Html;

/**
 * Class PlatformSupport
 *
 * Shared rendering for a PHP/database component's support status — the
 * element index's own "Platform" column (`Monitor::
 * platformComponentLineHtml()`, which adds the component's label/version
 * above it) and the Software tab's Platform table's "Support" column
 * (`MonitorsController::actionPlatform()`, which already has that same
 * label/version in its own adjacent columns, so only this line is
 * wanted) both want the exact same `"{support phrase} {duration}"` line,
 * the duration colored green/orange/red. One place, so the two never
 * drift apart.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class PlatformSupport {
    /**
     * Below this many days of remaining support, the "active support"
     * duration reads orange instead of green — ~6 months, the same
     * 30-day-month basis {@see compactDuration()} already uses.
     */
    private const int WARNING_DAYS = 180;

    /**
     * `"{support phrase} {duration}"`, e.g. `"active support 2yrs"`
     * (green) or `"end of life 6m ago"` (red) — just the one line, no
     * label or version (callers that need those render them
     * separately).
     *
     * @param array{status: string, eol: string|false} $component
     * @return string
     */
    public static function statusLineHtml(array $component): string {
        $eol = $component['eol'] ?? false;
        $days = self::durationDays($eol);

        // `endingSoon` reads no differently than `supported` here, since
        // the duration's own color (orange once under `WARNING_DAYS`)
        // already conveys the urgency a separate phrase would only
        // repeat.
        [$phrase, $durationHtml] = match ($component['status'] ?? null) {
            'eol' => [Craft::t('harbour', 'end of life'), $days !== null ? self::durationHtml($days, past: true, color: 'red') : null],
            'endingSoon', 'supported' => [
                Craft::t('harbour', 'active support'),
                $days !== null ? self::durationHtml($days, past: false, color: $days > self::WARNING_DAYS ? 'green' : 'orange') : null,
            ],
            default => [Craft::t('harbour', 'unknown support'), null],
        };

        $parts = array_filter([Html::encode($phrase), $durationHtml]);

        return Html::tag('div', implode(' ', $parts), ['class' => 'harbour-platform-status']);
    }

    /**
     * @param int $days
     * @param bool $past Whether this is time-since (eol already passed) rather than time-until.
     * @param string $color One of `'green'`, `'orange'`, `'red'` — matches a `.harbour-platform-duration--{$color}` modifier (admin.scss).
     * @return string
     */
    private static function durationHtml(int $days, bool $past, string $color): string {
        $text = $past
            ? Craft::t('harbour', '{duration} ago', ['duration' => self::compactDuration($days)])
            : self::compactDuration($days);

        return Html::tag('span', Html::encode($text), ['class' => "harbour-platform-duration--{$color}"]);
    }

    /**
     * @param string|false $eol
     * @return int|null Whole days between now and `$eol`, always positive, regardless of direction.
     */
    private static function durationDays(string|false $eol): ?int {
        if ($eol === false) return null;

        $eolDate = DateTimeHelper::toDateTime($eol);

        if ($eolDate === false) return null;

        return (int) floor(abs($eolDate->getTimestamp() - DateTimeHelper::currentUTCDateTime()->getTimestamp()) / 86400);
    }

    /**
     * Coarsest whole unit `$days` fits into, abbreviated — a dense index
     * cell has no room for a full `asRelativeTime()`-style phrase.
     *
     * @param int $days
     * @return string
     */
    private static function compactDuration(int $days): string {
        if ($days >= 365) {
            $years = intdiv($days, 365);

            return $years === 1 ? Craft::t('harbour', '1yr') : Craft::t('harbour', '{n}yrs', ['n' => $years]);
        }

        if ($days >= 30) return Craft::t('harbour', '{n}m', ['n' => intdiv($days, 30)]);
        if ($days >= 7) return Craft::t('harbour', '{n}w', ['n' => intdiv($days, 7)]);

        return Craft::t('harbour', '{n}d', ['n' => $days]);
    }
}
