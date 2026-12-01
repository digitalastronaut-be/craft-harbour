<?php

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\services\PollingService;

/**
 * Covers every private method here that doesn't itself reach into
 * `Craft::$app` -- `poll()`/`pollIncidents()`/`setIncidentStatus()`/
 * `reportAndClearCurrentOutage()` all write through `Db::update()` or read
 * `Craft::$app->getDb()` directly and belong in an integration suite instead.
 * `computeNeedsAttention()`'s own "is this update stale" branch needs
 * `Harbour::getInstance()->getSettings()`, a real booted plugin instance --
 * skipped here for the same reason, covered only up to the point where it
 * short-circuits before reaching that call (see the ATTENTION_CRITICAL/NONE
 * tests below).
 *
 * `Monitor` instances here are plain `newMonitor()` with no `id` set --
 * `getLastReport()`/`getLastIncidents()` only lazy-load from the database
 * when `id !== null` (see that method's own docblock), so an id-less
 * instance is exactly as DB-free as the `ActiveRecord` fixtures in Bouy's
 * own test suite.
 */
function invokePollingMethod(string $method, array $args) {
    return (new ReflectionMethod(PollingService::class, $method))->invokeArgs(new PollingService(), $args);
}

function statusFromReport(?array $report): string {
    return invokePollingMethod('statusFromReport', [$report]);
}

function nextMaintainedAt(Monitor $monitor, array $report): DateTime {
    return invokePollingMethod('nextMaintainedAt', [$monitor, $report]);
}

function computeNeedsAttention(array $report, DateTime $maintainedAt): string {
    return invokePollingMethod('computeNeedsAttention', [$report, $maintainedAt]);
}

function installedVersions(array $report): array {
    return invokePollingMethod('installedVersions', [$report]);
}

// =========================================================================
// statusFromReport()
// =========================================================================

it('is unreachable when the report is null -- Bouy answered with something unparseable', function () {
    expect(statusFromReport(null))->toBe(Monitor::STATUS_UNREACHABLE);
});

it('is healthy for any parsed report, regardless of its content', function () {
    expect(statusFromReport([]))->toBe(Monitor::STATUS_HEALTHY);
});

// =========================================================================
// installedVersions()
// =========================================================================

it('maps craft plus every plugin handle to its installed version', function () {
    $report = [
        'craft' => ['version' => '5.12.1'],
        'plugins' => [
            ['handle' => 'formie', 'version' => '3.1.41'],
            ['handle' => 'bouy', 'version' => '1.0.0'],
        ],
    ];

    expect(installedVersions($report))->toBe([
        'craft' => '5.12.1',
        'formie' => '3.1.41',
        'bouy' => '1.0.0',
    ]);
});

// =========================================================================
// nextMaintainedAt()
// =========================================================================

it('is "now" the first time a monitor is ever successfully polled', function () {
    $monitor = newMonitor();
    $monitor->lastMaintainedAt = null;
    $monitor->setLastReport(null);

    $result = nextMaintainedAt($monitor, ['craft' => ['version' => '5.12.1'], 'plugins' => []]);

    expect($result->getTimestamp())->toBeGreaterThan((new DateTime('-5 seconds'))->getTimestamp());
});

it('is "now" when a stamp exists but there was no prior report to compare against', function () {
    $monitor = newMonitor();
    $monitor->lastMaintainedAt = new DateTime('2020-01-01');
    $monitor->setLastReport(null);

    $result = nextMaintainedAt($monitor, ['craft' => ['version' => '5.12.1'], 'plugins' => []]);

    expect($result->getTimestamp())->toBeGreaterThan((new DateTime('-5 seconds'))->getTimestamp());
});

it('leaves the existing stamp alone when installed versions haven\'t changed since the last poll', function () {
    $existingStamp = new DateTime('2026-01-01 00:00:00');
    $report = ['craft' => ['version' => '5.12.1'], 'plugins' => [['handle' => 'formie', 'version' => '3.1.41']]];

    $monitor = newMonitor();
    $monitor->lastMaintainedAt = $existingStamp;
    $monitor->setLastReport($report);

    expect(nextMaintainedAt($monitor, $report))->toBe($existingStamp);
});

it('bumps the stamp to "now" once an installed version actually changed since the last poll', function () {
    $oldReport = ['craft' => ['version' => '5.12.0'], 'plugins' => [['handle' => 'formie', 'version' => '3.1.41']]];
    $newReport = ['craft' => ['version' => '5.12.1'], 'plugins' => [['handle' => 'formie', 'version' => '3.1.41']]];

    $monitor = newMonitor();
    $monitor->lastMaintainedAt = new DateTime('2026-01-01 00:00:00');
    $monitor->setLastReport($oldReport);

    $result = nextMaintainedAt($monitor, $newReport);

    expect($result->getTimestamp())->toBeGreaterThan((new DateTime('-5 seconds'))->getTimestamp());
});

// =========================================================================
// computeNeedsAttention()
// =========================================================================

it('is critical when packages.criticalVulnerabilityCount is above zero, with no pending release at all', function () {
    $report = ['packages' => ['criticalVulnerabilityCount' => 1], 'craft' => [], 'plugins' => []];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_CRITICAL);
});

it('is critical when craft itself has a pending critical release', function () {
    // `critical` here is the update report's own pre-computed flag (see
    // Bouy's `StatusService::_updateReport()`, `$update?->getHasCritical()`)
    // -- not something `computeNeedsAttention()` re-derives from `releases`
    // itself.
    $report = [
        'packages' => ['criticalVulnerabilityCount' => 0],
        'craft' => ['critical' => true, 'releases' => [['version' => '5.13.0', 'critical' => true]]],
        'plugins' => [],
    ];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_CRITICAL);
});

it('is critical when any plugin has a pending critical release', function () {
    $report = [
        'packages' => ['criticalVulnerabilityCount' => 0],
        'craft' => ['releases' => []],
        'plugins' => [['handle' => 'formie', 'critical' => true, 'releases' => [['version' => '3.1.42', 'critical' => true]]]],
    ];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_CRITICAL);
});

it('is none when there is nothing pending anywhere', function () {
    $report = [
        'packages' => ['criticalVulnerabilityCount' => 0],
        'craft' => ['releases' => []],
        'plugins' => [['handle' => 'formie', 'releases' => []]],
    ];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_NONE);
});

it('is critical when a platform component (PHP/database) has a critical vulnerability, with no pending release at all', function () {
    $report = [
        'packages' => ['criticalVulnerabilityCount' => 0],
        'craft' => ['releases' => []],
        'plugins' => [],
        'platform' => ['components' => [
            ['product' => 'php', 'vulnerabilities' => ['criticalCount' => 0]],
            ['product' => 'mysql', 'vulnerabilities' => ['criticalCount' => 1]],
        ]],
    ];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_CRITICAL);
});

it('is none when platform components have no report key at all -- older cached reports before `platform` existed', function () {
    $report = [
        'packages' => ['criticalVulnerabilityCount' => 0],
        'craft' => ['releases' => []],
        'plugins' => [],
    ];

    expect(computeNeedsAttention($report, new DateTime()))->toBe(Monitor::ATTENTION_NONE);
});
