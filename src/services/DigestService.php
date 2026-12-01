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

namespace digitalastronaut\craftharbour\services;

use craft\base\Component;
use craft\helpers\UrlHelper;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\DateRange;
use digitalastronaut\craftharbour\helpers\IncidentResolutionStatus;
use digitalastronaut\craftharbour\helpers\RelativeTime;

use Carbon\Carbon;

/**
 * Class DigestService
 *
 * Builds the data behind `jobs\SendDailyDigestEmailJob`'s daily summary
 * email — one pass over every enabled {@see Monitor}, bucketed into the
 * sections that email renders. Kept separate from the job itself so the
 * job stays a thin "render + send" wrapper, the same split `PollingService`/
 * `PollMonitorJob` already follow.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class DigestService extends Component {
    /**
     * One pass over every enabled monitor. The downtime section covers
     * today (`DateRange::RANGE_TODAY`, UTC) — always "today as of right
     * now", never a caller-chosen day, since `console\controllers\
     * DigestController::actionSend()` is the only caller and always
     * means "since midnight, today". The incidents section isn't
     * date-scoped at all — see {@see unresolvedIncidents()}.
     *
     * @return array{
     *     date: Carbon,
     *     monitorsUrl: string,
     *     monitorHealth: array{total: int, healthy: int, healthyPercent: int, unreachablePercent: int, incompatiblePercent: int},
     *     unhealthyMonitors: array<int, array{monitor: Monitor, status: string, statusLabel: string, statusColorKey: string}>,
     *     updatesByMonitor: array<int, array{monitor: Monitor, counts: array{major: int, minor: int, patch: int}, isCritical: bool}>,
     *     incidentsByMonitor: array<int, array{monitor: Monitor, incidentsUrl: string, incidents: array}>,
     *     downtimeByMonitor: array<int, array{monitor: Monitor, uptimeUrl: string, episodes: array, totalDowntimeSeconds: int}>,
     * }
     */
    public function build(): array {
        [$start, $end] = DateRange::resolve(DateRange::RANGE_TODAY);

        $totalMonitors = 0;
        $healthyMonitors = 0;
        $unreachableMonitors = 0;
        $incompatibleMonitors = 0;
        $unhealthyMonitors = [];
        $updatesByMonitor = [];
        $incidentsByMonitor = [];
        $downtimeByMonitor = [];

        foreach (Monitor::find()->all() as $monitor) {
            /** @var Monitor $monitor */
            $status = $monitor->getStatus();
            $totalMonitors++;

            if ($status === Monitor::STATUS_HEALTHY) $healthyMonitors++;
            if ($status === Monitor::STATUS_UNREACHABLE) $unreachableMonitors++;
            if ($status === Monitor::STATUS_INCOMPATIBLE) $incompatibleMonitors++;

            if (in_array($status, [Monitor::STATUS_UNREACHABLE, Monitor::STATUS_INCOMPATIBLE], true)) {
                $unhealthyMonitors[] = [
                    'monitor' => $monitor,
                    'status' => $status,
                    'statusLabel' => Monitor::statuses()[$status]['label'] ?? $status,
                    'statusColorKey' => $status === Monitor::STATUS_UNREACHABLE ? 'red' : 'violet',
                ];
            }

            // Incompatible means Bouy answered with a `bouy.apiVersion` this
            // Harbour can't parse (see `STATUS_INCOMPATIBLE`'s own docblock),
            // so every section below would only be reading whatever stale
            // `lastReport`/`lastIncidents` predate that — stale enough to be
            // misleading in a dated daily summary. The health section above
            // already surfaces the monitor itself; nothing else about it is
            // trustworthy enough to report on today.
            if ($status === Monitor::STATUS_INCOMPATIBLE) continue;

            // Platform (PHP/database) bumps counted the exact same
            // major/minor/patch way package bumps already are, and folded
            // into the same tally — the element index's own "Updates"
            // column doesn't give the Platform table's bumps a badge of
            // their own either, so this digest doesn't either. Same
            // `Monitor::getPlatformUpdateBumpCounts()` that column reads,
            // not a second computation of its own.
            $packageCounts = $monitor->getUpdateBumpCounts();
            $platformCounts = $monitor->getPlatformUpdateBumpCounts();
            $counts = [
                'major' => $packageCounts['major'] + $platformCounts['major'],
                'minor' => $packageCounts['minor'] + $platformCounts['minor'],
                'patch' => $packageCounts['patch'] + $platformCounts['patch'],
            ];

            // Same `$isCritical` signal `Monitor::updatesBadgeHtml()` leads
            // its chip with, and the same reason a monitor qualifies here
            // even with zero pending bumps: a vulnerability-driven critical
            // with no version bump yet available is still worth a row.
            // Already covers a critical platform vulnerability too — see
            // `PollingService::computeNeedsAttention()`.
            $isCriticalUpdate = $monitor->needsAttention === Monitor::ATTENTION_CRITICAL;

            if (array_sum($counts) > 0 || $isCriticalUpdate) {
                $updatesByMonitor[] = ['monitor' => $monitor, 'counts' => $counts, 'isCritical' => $isCriticalUpdate];
            }

            $incidents = $this->unresolvedIncidents($monitor);
            if ($incidents) {
                $incidentsByMonitor[] = [
                    'monitor' => $monitor,
                    'incidentsUrl' => $monitor->getIncidentsUrl(),
                    'incidents' => $incidents,
                ];
            }

            $episodes = $this->todaysDowntime($monitor, $start, $end);
            if ($episodes) {
                $downtimeByMonitor[] = [
                    'monitor' => $monitor,
                    'uptimeUrl' => UrlHelper::cpUrl("harbour/monitors/{$monitor->id}/uptime"),
                    'episodes' => $episodes,
                    'totalDowntimeSeconds' => array_sum(array_column($episodes, 'durationSeconds')),
                ];
            }
        }

        return [
            'date' => $start,
            'monitorsUrl' => UrlHelper::cpUrl('harbour/monitors'),
            // Three whole-number percentages behind the "Monitor health"
            // section's bar chart — healthy/unreachable/incompatible,
            // same three-way split `$unhealthyMonitors` below already
            // carries (and the same `red`/`violet` it colors them),
            // rather than only the binary healthy-vs-not this used to
            // collapse to: unreachable and incompatible read as two
            // different problems to a maintainer (the site is actually
            // down, vs. it answered but Harbour can't trust its report's
            // shape), and the bar should say which.
            //
            // Rounding `unreachable`/`incompatible` independently and
            // handing `healthy` the remainder (rather than rounding all
            // three) is what guarantees the three widths always sum to
            // exactly 100 — the one property that actually matters for a
            // row of `<td width="X%">`s, exact per-tier accuracy doesn't.
            // `0` throughout for `$totalMonitors === 0` rather than a
            // division-by-zero NAN; the section guards on `total > 0`
            // before rendering the bar at all, so these go unused then.
            'monitorHealth' => [
                'total' => $totalMonitors,
                'healthy' => $healthyMonitors,
                'healthyPercent' => $totalMonitors > 0 ? max(0, 100 - (int) round($unreachableMonitors / $totalMonitors * 100) - (int) round($incompatibleMonitors / $totalMonitors * 100)) : 0,
                'unreachablePercent' => $totalMonitors > 0 ? (int) round($unreachableMonitors / $totalMonitors * 100) : 0,
                'incompatiblePercent' => $totalMonitors > 0 ? (int) round($incompatibleMonitors / $totalMonitors * 100) : 0,
            ],
            'unhealthyMonitors' => $unhealthyMonitors,
            'updatesByMonitor' => $updatesByMonitor,
            'incidentsByMonitor' => $incidentsByMonitor,
            'downtimeByMonitor' => $downtimeByMonitor,
        ];
    }

    /**
     * `$monitor`'s cached `lastIncidents` snapshot, filtered down to the
     * ones still `IncidentResolutionStatus::UNRESOLVED` — deliberately
     * not scoped to "first occurred today": resolving (or deliberately
     * ignoring) an incident is on the maintainer, and an unresolved one
     * from last week is exactly as much their responsibility today as a
     * brand new one, so this keeps surfacing it in every digest until
     * someone actually does one or the other, rather than only
     * mentioning it once on the day it first appeared.
     *
     * @param Monitor $monitor
     * @return array
     */
    private function unresolvedIncidents(Monitor $monitor): array {
        $incidents = $monitor->getLastIncidents() ?? [];

        $unresolved = array_filter(
            $incidents,
            static fn(array $incident): bool => ($incident['resolutionStatus'] ?? IncidentResolutionStatus::UNRESOLVED) === IncidentResolutionStatus::UNRESOLVED,
        );

        // `url`/`lastSeenLabel` aren't something Bouy's own incident
        // payload carries (it knows nothing about Harbour's CP routes or
        // this plugin's own relative-time formatting) — stamped on here
        // so the email template stays pure presentation and agrees with
        // the CP's own "Error monitoring" table on what "human format"
        // means (see `RelativeTime::ago()`'s own docblock).
        return array_values(array_map(
            static fn(array $incident): array => [
                ...$incident,
                'url' => UrlHelper::cpUrl("harbour/monitors/{$monitor->id}/incidents/{$incident['fingerprint']}"),
                'lastSeenLabel' => RelativeTime::ago($incident['lastOccurredAt'] ?? null),
            ],
            $unresolved,
        ));
    }

    /**
     * `$monitor`'s downtime episodes clipped to today, via the same
     * `DowntimeService` the Uptime tab's own stat tiles already read
     * through — a failed fetch (`getEpisodes()` returning `null`) is
     * treated as "nothing to report" rather than surfaced as an error of
     * its own, same as every other Bouy-fetch failure in this plugin.
     *
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array
     */
    private function todaysDowntime(Monitor $monitor, Carbon $start, Carbon $end): array {
        $episodes = Harbour::getInstance()->getDowntime()->getEpisodes($monitor, $start, $end);

        if ($episodes === null) return [];

        return Harbour::getInstance()->getDowntime()->episodesInRange($episodes, $start->toDateTime(), $end->toDateTime());
    }
}
