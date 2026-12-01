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

use Craft;
use craft\base\Component;
use craft\helpers\Db;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\ApiCompatibility;
use digitalastronaut\craftharbour\helpers\IncidentResolutionStatus;
use digitalastronaut\craftharbour\helpers\Table;

use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * Class PollingService
 *
 * The one place `Monitor::$lastStatus`/`$lastCheckedAt`/
 * `$lastResponseTimeMs`/`$lastError`/`$lastReport`/`$lastIncidents`/
 * `$lastMaintainedAt`/`$needsAttention`/`$consecutiveFailureCount`/
 * `$currentOutage` ever get written — called both by the background
 * `PollMonitorJob` and synchronously by `MonitorsController::
 * actionTestConnection()`, so a manual "Test connection" click and a
 * cron tick always produce identical results.
 *
 * Writes straight to {@see Table::HARBOUR_MONITORS} via `Db::update()`
 * rather than going through a full element save — this is a status
 * refresh, not a content edit, and running every poll tick through
 * `saveElement()` (search index updates, change-tracking, etc.) would
 * buy nothing.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class PollingService extends Component {
    /**
     * Same test-only override as `ResponseTimeService::$guzzleClient` — see
     * that property's own docblock. Shared by every one of this service's
     * four outbound calls (`poll()`, `pollIncidents()`,
     * `setIncidentStatus()`, `reportAndClearCurrentOutage()`) via
     * {@see client()}.
     */
    public ?Client $guzzleClient = null;

    /**
     * @return Client
     */
    private function client(): Client {
        return $this->guzzleClient ??= Craft::createGuzzleClient();
    }

    /**
     * @param Monitor $monitor
     * @return array{status: string, responseTimeMs: int|null, error: string|null, checkedAt: DateTime}
     */
    public function poll(Monitor $monitor): array {
        $checkedAt = new DateTime();
        $start = microtime(true);

        try {
            $response = $this->client()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/status', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'timeout' => 10,
            ]);

            $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
            $report = json_decode((string) $response->getBody(), true);
            $report = is_array($report) ? $report : null;

            // Bouy answered, but if its contract version isn't one this
            // Harbour understands, nothing below this point — maintenance
            // diffing, needs-attention, incident polling, every chart that
            // reads `lastReport` — can trust what `$report` actually
            // contains. Caught *before* any of that runs, not after,
            // rather than parsing a shape that might not mean what this
            // code assumes it means. See `ApiCompatibility`.
            if ($report !== null && !ApiCompatibility::isSupported($report['bouy']['apiVersion'] ?? null)) {
                return $this->pollIncompatible($monitor, $report, $responseTimeMs, $checkedAt);
            }

            $status = $this->statusFromReport($report);

            // Null only when the body couldn't be parsed at all — leave
            // maintenance tracking untouched then too, same reasoning as
            // the failure branch below: no report means nothing new is
            // known about update posture.
            $maintainedAt = null;
            $needsAttention = null;

            if ($report !== null) {
                $maintainedAt = $this->nextMaintainedAt($monitor, $report);
                $needsAttention = $this->computeNeedsAttention($report, $maintainedAt);
            }

            $this->writeResult($monitor, $status, $responseTimeMs, null, $report, maintainedAt: $maintainedAt, needsAttention: $needsAttention);

            // Best-effort, its own try/catch: a failure fetching incidents
            // shouldn't undo the status result above. Response times
            // aren't polled here at all — Harbour fetches those on demand
            // from Bouy's range endpoint, cached, rather than accumulating
            // a second copy (see `ResponseTimeService`).
            $this->pollIncidents($monitor);
            $this->updateFailureStreak($monitor, true, null, null, null, $checkedAt);

            return ['status' => $status, 'responseTimeMs' => $responseTimeMs, 'error' => null, 'checkedAt' => $checkedAt];
        } catch (Throwable $e) {
            $responseTimeMs = (int) round((microtime(true) - $start) * 1000);
            $error = $e->getMessage();

            // Deliberately doesn't touch `lastReport` — a failed poll
            // shouldn't erase the last known-good data, only the
            // live status/error/timing.
            $this->writeResult($monitor, Monitor::STATUS_UNREACHABLE, $responseTimeMs, $error, null, keepExistingReport: true);

            $classification = Harbour::getInstance()->getDiagnostics()->classify($e);
            $httpStatus = $e instanceof RequestException ? $e->getResponse()?->getStatusCode() : null;

            $this->updateFailureStreak($monitor, false, $classification['stage'], $classification['message'], $httpStatus, $checkedAt);

            return ['status' => Monitor::STATUS_UNREACHABLE, 'responseTimeMs' => $responseTimeMs, 'error' => $error, 'checkedAt' => $checkedAt];
        }
    }

    /**
     * The branch `poll()` takes when Bouy answered but reported a
     * `bouy.apiVersion` this Harbour doesn't support. Deliberately mirrors
     * the *success* path's bookkeeping, not the failure path's: the site
     * itself is up and reachable (`updateFailureStreak(..., true, ...)`,
     * clearing any in-flight outage same as a real healthy poll would),
     * only the report's shape is untrusted. `lastReport`/`lastIncidents`
     * are left exactly as they were (`keepExistingReport: true`, and
     * `pollIncidents()` is never called) rather than overwritten with
     * data this version of Harbour can't safely interpret — the charts
     * and columns that read them keep showing the last known-good poll
     * instead of going blank.
     *
     * @param Monitor $monitor
     * @param array $report
     * @param int $responseTimeMs
     * @param DateTime $checkedAt
     * @return array{status: string, responseTimeMs: int, error: string|null, checkedAt: DateTime}
     */
    private function pollIncompatible(Monitor $monitor, array $report, int $responseTimeMs, DateTime $checkedAt): array {
        $apiVersion = $report['bouy']['apiVersion'] ?? null;
        $message = ApiCompatibility::incompatibleMessage($apiVersion);

        $this->writeResult($monitor, Monitor::STATUS_INCOMPATIBLE, $responseTimeMs, $message, $report, keepExistingReport: true);
        $this->updateFailureStreak($monitor, true, null, null, null, $checkedAt);

        return ['status' => Monitor::STATUS_INCOMPATIBLE, 'responseTimeMs' => $responseTimeMs, 'error' => $message, 'checkedAt' => $checkedAt];
    }

    /**
     * Keeps `Monitor::$consecutiveFailureCount` and `$currentOutage` in
     * sync with this poll's outcome. A success resets the streak and, if
     * an outage was in flight, reports the now-complete window to Bouy's
     * `bouy_downtime` and clears it (`reportAndClearCurrentOutage()`). A
     * failure increments the streak and starts or refreshes whatever's
     * in flight (`trackCurrentOutage()`) — unlike an earlier, threshold-
     * gated version of this, tracking starts on the very first failure,
     * not once some count crosses a configured minimum, so the eventual
     * reported duration reflects the real first failure.
     *
     * @param Monitor $monitor
     * @param bool $success
     * @param string|null $failureStage
     * @param string|null $failureMessage
     * @param int|null $httpStatus
     * @param DateTime $checkedAt
     * @return void
     */
    private function updateFailureStreak(Monitor $monitor, bool $success, ?string $failureStage, ?string $failureMessage, ?int $httpStatus, DateTime $checkedAt): void {
        if ($success) {
            if ($monitor->consecutiveFailureCount > 0) {
                Db::update(Table::HARBOUR_MONITORS, ['consecutiveFailureCount' => 0], ['id' => $monitor->id]);
                $monitor->consecutiveFailureCount = 0;
            }

            $this->reportAndClearCurrentOutage($monitor, $checkedAt);

            return;
        }

        Db::update(Table::HARBOUR_MONITORS, ['consecutiveFailureCount' => $monitor->consecutiveFailureCount + 1], ['id' => $monitor->id]);
        $monitor->consecutiveFailureCount++;

        $this->trackCurrentOutage($monitor, $failureStage ?? DiagnosticsService::STAGE_UNKNOWN, $httpStatus, $failureMessage, $checkedAt);
    }

    /**
     * Starts (on the first failure of a new streak) or refreshes (on
     * every failure after that) `Monitor::$currentOutage`. `startedAt`
     * and the *initial* stage/status are written once, on the branch
     * where `getCurrentOutage()` is still `null`, and never touched
     * again until `reportAndClearCurrentOutage()` clears the whole
     * thing; `last*` gets overwritten on every single failed poll, so
     * whatever's there by the time recovery happens already *is* "the
     * stage right before it came back" — no separate bookkeeping needed
     * to track that.
     *
     * @param Monitor $monitor
     * @param string $stage One of `DiagnosticsService::STAGE_*`.
     * @param int|null $httpStatus
     * @param string|null $message
     * @param DateTime $checkedAt
     * @return void
     */
    private function trackCurrentOutage(Monitor $monitor, string $stage, ?int $httpStatus, ?string $message, DateTime $checkedAt): void {
        $outage = $monitor->getCurrentOutage() ?? [
            'startedAt' => Db::prepareDateForDb($checkedAt),
            'initialStage' => $stage,
            'initialHttpStatus' => $httpStatus,
        ];

        $outage['lastStage'] = $stage;
        $outage['lastHttpStatus'] = $httpStatus;
        $outage['lastMessage'] = $message !== null ? mb_substr($message, 0, 500) : null;

        Db::update(Table::HARBOUR_MONITORS, ['currentOutage' => $outage], ['id' => $monitor->id]);
        $monitor->setCurrentOutage($outage);
    }

    /**
     * If an outage is in flight, POSTs the now-complete window to Bouy's
     * `actions/bouy/downtime/report` and clears `$currentOutage` — a
     * no-op (no write, no HTTP call) when nothing's in flight, so a
     * routine successful poll on an already-healthy monitor doesn't
     * touch anything. Best-effort, one attempt: a failed POST is logged
     * and dropped rather than retried — the same tradeoff `pollIncidents()`/
     * `setIncidentStatus()` already make for a failure this infrequent not
     * being worth a retry queue — and `currentOutage` is cleared either
     * way, so a persistent Bouy-side problem can't leave this monitor
     * stuck "reporting" the same outage forever.
     *
     * @param Monitor $monitor
     * @param DateTime $checkedAt
     * @return void
     */
    private function reportAndClearCurrentOutage(Monitor $monitor, DateTime $checkedAt): void {
        $outage = $monitor->getCurrentOutage();

        if ($outage === null) return;

        try {
            $this->client()->post(rtrim($monitor->baseUrl, '/') . '/actions/bouy/downtime/report', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'json' => [
                    'startedAt' => $outage['startedAt'],
                    'endedAt' => Db::prepareDateForDb($checkedAt),
                    'initialFailureStage' => $outage['initialStage'],
                    'initialHttpStatus' => $outage['initialHttpStatus'],
                    'failureStage' => $outage['lastStage'],
                    'httpStatus' => $outage['lastHttpStatus'],
                    'message' => $outage['lastMessage'],
                ],
                'timeout' => 10,
            ]);
        } catch (Throwable $e) {
            Craft::warning("Couldn't report downtime for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);
        }

        Db::update(Table::HARBOUR_MONITORS, ['currentOutage' => null], ['id' => $monitor->id]);
        $monitor->setCurrentOutage(null);
    }

    /**
     * @param Monitor $monitor
     * @param array $incidents
     * @return void
     */
    private function writeLastIncidents(Monitor $monitor, array $incidents): void {
        Db::update(Table::HARBOUR_MONITORS, ['lastIncidents' => $incidents], ['id' => $monitor->id]);
        $monitor->setLastIncidents($incidents);
    }

    /**
     * Pulls the current incident list from `actions/bouy/incidents` and
     * caches it as `Monitor::$lastIncidents`, the same bounded-snapshot
     * shape `lastReport` already uses for version data — Bouy only ever
     * returns its top 50 grouped incidents (see `IncidentsService::
     * getReport()`), never one row per occurrence, so this stays small
     * regardless of how much traffic the monitored site gets.
     *
     * Called from `poll()` only — including when `poll()` itself runs as
     * the near-real-time reaction to Bouy's "new incident" ping (see
     * `IncidentsController::actionNotify()`'s `PollMonitorJob`), not just
     * on a routine cron tick. A failure here is only ever logged, never
     * thrown, so it can't take down the status half of that same poll.
     *
     * @param Monitor $monitor
     * @return void
     */
    public function pollIncidents(Monitor $monitor): void {
        try {
            $response = $this->client()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/incidents', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $incidents = is_array($body) ? ($body['incidents'] ?? null) : null;

            if (!is_array($incidents)) return;

            $this->writeLastIncidents($monitor, $incidents);
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull incidents for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * POSTs to Bouy's `actions/bouy/incidents/set-resolution-status` to
     * set `$fingerprint`'s resolution status — Harbour's one write call
     * against Bouy, the flip side of `pollIncidents()`'s read-only GET.
     * Updates the cached `lastIncidents` snapshot in place on success so
     * the incident detail page/"Error monitoring" table reflect the
     * change immediately, without waiting for the next poll.
     *
     * @param Monitor $monitor
     * @param string $fingerprint
     * @param string $resolutionStatus One of `IncidentResolutionStatus::handles()`.
     * @return bool Whether the call succeeded.
     */
    public function setIncidentStatus(Monitor $monitor, string $fingerprint, string $resolutionStatus): bool {
        try {
            $this->client()->post(rtrim($monitor->baseUrl, '/') . '/actions/bouy/incidents/set-resolution-status', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'json' => ['fingerprint' => $fingerprint, 'resolutionStatus' => $resolutionStatus],
                'timeout' => 10,
            ]);
        } catch (Throwable $e) {
            Craft::warning("Couldn't set incident status for {$fingerprint} on monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return false;
        }

        $incidents = $monitor->getLastIncidents() ?? [];

        foreach ($incidents as &$incident) {
            if (($incident['fingerprint'] ?? null) === $fingerprint) {
                $incident['resolutionStatus'] = $resolutionStatus;
                $incident['resolvedAt'] = $resolutionStatus === IncidentResolutionStatus::RESOLVED
                    ? Db::prepareDateForDb(new DateTime())
                    : null;
                break;
            }
        }
        unset($incident);

        Db::update(Table::HARBOUR_MONITORS, ['lastIncidents' => $incidents], ['id' => $monitor->id]);
        $monitor->setLastIncidents($incidents);

        return true;
    }

    /**
     * `Monitor::$lastStatus` is connection health only — whether Bouy's
     * status endpoint returned something Harbour could actually parse,
     * not anything about the site's own update/incident/response-time
     * health (the element index's "Updates" column, `MonitorSoftwareField`'s
     * per-item badges, and the incidents tab each already surface those
     * independently).
     *
     * @param array|null $report
     * @return string
     */
    private function statusFromReport(?array $report): string {
        return $report === null ? Monitor::STATUS_UNREACHABLE : Monitor::STATUS_HEALTHY;
    }

    /**
     * @param Monitor $monitor
     * @param string $status
     * @param int $responseTimeMs
     * @param string|null $error
     * @param array|null $report
     * @param bool $keepExistingReport
     * @param DateTime|null $maintainedAt Null leaves `lastMaintainedAt` untouched — same
     *     reasoning as `$keepExistingReport`, used whenever `$report` is null and nothing
     *     new is known about update posture.
     * @param string|null $needsAttention Null leaves `needsAttention` untouched, see `$maintainedAt`.
     * @return void
     */
    private function writeResult(
        Monitor $monitor,
        string $status,
        int $responseTimeMs,
        ?string $error,
        ?array $report,
        bool $keepExistingReport = false,
        ?DateTime $maintainedAt = null,
        ?string $needsAttention = null,
    ): void {
        $values = [
            'lastStatus' => $status,
            'lastCheckedAt' => Db::prepareDateForDb(new DateTime()),
            'lastResponseTimeMs' => $responseTimeMs,
            'lastError' => $error !== null ? mb_substr($error, 0, 500) : null,
        ];

        if (!$keepExistingReport) $values['lastReport'] = $report;
        if ($maintainedAt !== null) $values['lastMaintainedAt'] = Db::prepareDateForDb($maintainedAt);
        if ($needsAttention !== null) $values['needsAttention'] = $needsAttention;

        Db::update(Table::HARBOUR_MONITORS, $values, ['id' => $monitor->id]);

        $monitor->lastStatus = $status;
        $monitor->lastCheckedAt = new DateTime();
        $monitor->lastResponseTimeMs = $responseTimeMs;
        $monitor->lastError = $error;
        if (!$keepExistingReport) $monitor->setLastReport($report);
        if ($maintainedAt !== null) $monitor->lastMaintainedAt = $maintainedAt;
        if ($needsAttention !== null) $monitor->needsAttention = $needsAttention;
    }

    /**
     * The `lastMaintainedAt` this poll should write: "now" the first time
     * a monitor is ever successfully polled (no prior report, or a prior
     * report but no stamp yet — e.g. a monitor polled before this column
     * existed) or whenever an installed version actually moved since the
     * last poll, otherwise the existing stamp is left alone.
     *
     * Reads `$monitor->getLastReport()` — the pre-write snapshot — so this
     * must be called before `writeResult()` replaces it.
     *
     * @param Monitor $monitor
     * @param array $report
     * @return DateTime
     */
    private function nextMaintainedAt(Monitor $monitor, array $report): DateTime {
        $oldReport = $monitor->getLastReport();

        if ($oldReport === null || $monitor->lastMaintainedAt === null) {
            return new DateTime();
        }

        if ($this->installedVersions($oldReport) !== $this->installedVersions($report)) {
            return new DateTime();
        }

        return $monitor->lastMaintainedAt;
    }

    /**
     * `['craft' => version, '<pluginHandle>' => version, ...]`, compared
     * between polls by {@see nextMaintainedAt()} to detect whether
     * anything was actually updated.
     *
     * @param array $report
     * @return array<string, string|null>
     */
    private function installedVersions(array $report): array {
        $versions = ['craft' => $report['craft']['version'] ?? null];

        foreach ($report['plugins'] ?? [] as $plugin) {
            if (isset($plugin['handle'])) $versions[$plugin['handle']] = $plugin['version'] ?? null;
        }

        return $versions;
    }

    /**
     * The urgency tier this poll should write — see `Monitor::ATTENTION_*`.
     * A pending *critical* release (Craft or any plugin) is always urgent,
     * regardless of staleness; a non-critical one only becomes urgent once
     * `$maintainedAt` is older than the plugin's configured
     * `staleMaintenanceDays` threshold. A critical vulnerability is treated
     * exactly like a critical Craft/plugin release — urgent immediately,
     * not staleness-gated — since both are the same kind of "this site is
     * running known-exploitable code" signal, regardless of which of the
     * three sources it came from: `report.packages.criticalVulnerabilityCount`
     * (composer/npm, Bouy's own `PackagesService::getSummaryCounts()`) or
     * any `report.platform.components[].vulnerabilities.criticalCount`
     * (PHP/database, Bouy's `PlatformService::vulnerabilitySummary()`).
     *
     * The platform check is deliberately unconditional — never gated by
     * `Settings::$phpVersionTracking`/`$mysqlVersionTracking`. Those two
     * settings only control whether a same-line-only vs. latest-overall
     * version comparison counts as "an update is available" (see
     * `MonitorsController::actionPlatform()`); a critical CVE against the
     * version actually installed is a different signal entirely and would
     * stay true either way, so suppressing it here just because the admin
     * doesn't want to be nagged about a newer MySQL *line* would hide a
     * real, exploitable vulnerability on the version they're still
     * running.
     *
     * @param array $report
     * @param DateTime $maintainedAt
     * @return string
     */
    private function computeNeedsAttention(array $report, DateTime $maintainedAt): string {
        $hasCriticalUpdate = ($report['packages']['criticalVulnerabilityCount'] ?? 0) > 0;

        foreach ($report['platform']['components'] ?? [] as $component) {
            if (($component['vulnerabilities']['criticalCount'] ?? 0) > 0) {
                $hasCriticalUpdate = true;
                break;
            }
        }

        $hasAnyUpdate = false;

        foreach ([$report['craft'] ?? [], ...($report['plugins'] ?? [])] as $component) {
            if (empty($component['releases'])) continue;

            $hasAnyUpdate = true;

            if (!empty($component['critical'])) $hasCriticalUpdate = true;
        }

        if ($hasCriticalUpdate) return Monitor::ATTENTION_CRITICAL;
        if (!$hasAnyUpdate) return Monitor::ATTENTION_NONE;

        $staleDays = Harbour::getInstance()->getSettings()->staleMaintenanceDays;
        $staleSince = (new DateTime())->modify("-{$staleDays} days");

        return $maintainedAt < $staleSince ? Monitor::ATTENTION_ELEVATED : Monitor::ATTENTION_NONE;
    }
}
