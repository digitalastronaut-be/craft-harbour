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
use craft\enums\Color;

/**
 * Class IncidentResolutionStatus
 *
 * The three values an incident's `resolutionStatus` can hold — ported
 * from, not imported from, Bouy's own `IncidentsService::
 * RESOLUTION_STATUS_*`/`RESOLUTION_STATUSES` (same duplication
 * `DateRange`'s own docblock already explains the precedent for:
 * Harbour has no PHP dependency on Bouy, only an HTTP one). Single
 * source of truth on this side for the label/color pair every
 * consumer needs — the "Error monitoring" table's chip
 * (`MonitorsController::incidentTableRow()`), the incident detail
 * page's status dropdown (`_incident.twig`), and that same page's
 * `actionSetIncidentStatus()` validation.
 *
 * `IGNORED` is the one addition beyond plain Resolved/Unresolved: for
 * a bug with no feasible fix — a DB transaction failing once or twice
 * a month is a real 500, but not one worth chasing most of the time —
 * that would otherwise keep reading as "unresolved" forever.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
final class IncidentResolutionStatus {
    public const string UNRESOLVED = 'unresolved';
    public const string RESOLVED = 'resolved';
    public const string IGNORED = 'ignored';

    /**
     * @return string[]
     */
    public static function handles(): array {
        return [self::UNRESOLVED, self::RESOLVED, self::IGNORED];
    }

    /**
     * @param string $status One of {@see handles()}.
     * @return string
     */
    public static function label(string $status): string {
        return match ($status) {
            self::RESOLVED => Craft::t('harbour', 'Resolved'),
            self::IGNORED => Craft::t('harbour', 'Ignored'),
            default => Craft::t('harbour', 'Unresolved'),
        };
    }

    /**
     * Red for an open problem, teal for a fixed one — the same "bad"/
     * "good" colors `MonitorsController` already uses elsewhere for
     * package/platform status chips — and gray for Ignored, reading as
     * deliberately set aside rather than either of those.
     *
     * @param string $status One of {@see handles()}.
     * @return Color
     */
    public static function color(string $status): Color {
        return match ($status) {
            self::RESOLVED => Color::Teal,
            self::IGNORED => Color::Gray,
            default => Color::Red,
        };
    }

    /**
     * Option list for the incident detail page's `Craft.CustomSelect`
     * (`_includes/forms/customSelect`) — no `icon`/`iconColor` here,
     * unlike {@see color()}'s own chip-facing use: a dropdown lists all
     * three values side by side, where a color dot would just be
     * visual noise next to a one-word label everyone already has to
     * read anyway.
     *
     * @return array<int, array{value: string, label: string}>
     */
    public static function options(): array {
        return array_map(static fn(string $status): array => [
            'value' => $status,
            'label' => self::label($status),
        ], self::handles());
    }
}
