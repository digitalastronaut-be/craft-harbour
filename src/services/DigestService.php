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
     *     unhealthyMonitors: array<int, array{monitor: Monitor, status: string, statusLabel: string, statusColorKey: string}>,
     *     updatesByMonitor: array<int, array{monitor: Monitor, counts: array{major: int, minor: int, patch: int}}>,
     *     vulnerabilitiesByMonitor: array<int, array{monitor: Monitor, counts: array{critical: int, high: int, medium: int, low: int, unknown: int}}>,
     *     incidentsByMonitor: array<int, array{monitor: Monitor, incidentsUrl: string, incidents: array}>,
     *     downtimeByMonitor: array<int, array{monitor: Monitor, uptimeUrl: string, episodes: array, totalDowntimeSeconds: int}>,
     * }
     */
    public function build(): array {
        [$start, $end] = DateRange::resolve(DateRange::RANGE_TODAY);

        $unhealthyMonitors = [];
        $updatesByMonitor = [];
        $vulnerabilitiesByMonitor = [];
        $incidentsByMonitor = [];
        $downtimeByMonitor = [];

        foreach (Monitor::find()->all() as $monitor) {
            /** @var Monitor $monitor */
            $status = $monitor->getStatus();

            if (in_array($status, [Monitor::STATUS_UNREACHABLE, Monitor::STATUS_INCOMPATIBLE], true)) {
                $unhealthyMonitors[] = [
                    'monitor' => $monitor,
                    'status' => $status,
                    'statusLabel' => Monitor::statuses()[$status]['label'] ?? $status,
                    'statusColorKey' => $status === Monitor::STATUS_UNREACHABLE ? 'red' : 'violet',
                ];
            }

            $updateCounts = $monitor->getUpdateBumpCounts();
            if (array_sum($updateCounts) > 0) {
                $updatesByMonitor[] = ['monitor' => $monitor, 'counts' => $updateCounts];
            }

            $vulnerabilityCounts = $monitor->getVulnerabilitySeverityCounts();
            if (array_sum($vulnerabilityCounts) > 0) {
                $vulnerabilitiesByMonitor[] = ['monitor' => $monitor, 'counts' => $vulnerabilityCounts];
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
            'unhealthyMonitors' => $unhealthyMonitors,
            'updatesByMonitor' => $updatesByMonitor,
            'vulnerabilitiesByMonitor' => $vulnerabilitiesByMonitor,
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

        // `url`/`firstSeenLabel`/`lastSeenLabel` aren't something Bouy's
        // own incident payload carries (it knows nothing about Harbour's
        // CP routes or this plugin's own relative-time formatting) —
        // stamped on here so the email template stays pure presentation
        // and agrees with the CP's own "Error monitoring" table on what
        // "human format" means (see `RelativeTime::ago()`'s own
        // docblock).
        return array_values(array_map(
            static fn(array $incident): array => [
                ...$incident,
                'url' => UrlHelper::cpUrl("harbour/monitors/{$monitor->id}/incidents/{$incident['fingerprint']}"),
                'firstSeenLabel' => RelativeTime::ago($incident['firstOccurredAt'] ?? null),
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
