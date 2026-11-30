<?php

use digitalastronaut\craftharbour\elements\Monitor;

// `getUpdateBumpCounts()`/`getVulnerabilitySeverityCounts()` are public
// (DigestService needs them too) and read `$report` off the monitor's own
// `lastReport` rather than taking it as a parameter — these helpers just
// adapt this file's existing "pass a report in, get counts out" calls to
// that shape, via `setLastReport()` on a constructor-less instance.
function updateBumpCounts(array $report): array {
    $monitor = newMonitor();
    $monitor->setLastReport($report);

    return $monitor->getUpdateBumpCounts();
}

function mergedSeverityCounts(array $report): array {
    $monitor = newMonitor();
    $monitor->setLastReport($report);

    return $monitor->getVulnerabilitySeverityCounts();
}

// =========================================================================
// updateBumpCounts()
// =========================================================================

it('reads packages.updateCounts straight off the report', function () {
    $report = ['packages' => ['updateCounts' => ['major' => 1, 'minor' => 2, 'patch' => 3]]];

    expect(updateBumpCounts($report))->toBe(['major' => 1, 'minor' => 2, 'patch' => 3]);
});

it('defaults every bump type to zero when updateCounts is missing', function () {
    expect(updateBumpCounts(['packages' => []]))->toBe(['major' => 0, 'minor' => 0, 'patch' => 0]);
});

// =========================================================================
// mergedSeverityCounts()
// =========================================================================

it('sums composer/npm severity counts with every platform component\'s own vulnerability counts', function () {
    $report = [
        'packages' => ['severityCounts' => ['critical' => 1, 'high' => 0, 'medium' => 2, 'low' => 0, 'unknown' => 0]],
        'platform' => [
            'components' => [
                ['vulnerabilities' => ['criticalCount' => 1, 'highCount' => 1, 'mediumCount' => 0, 'lowCount' => 0, 'unknownCount' => 0]],
                ['vulnerabilities' => ['criticalCount' => 0, 'highCount' => 0, 'mediumCount' => 0, 'lowCount' => 1, 'unknownCount' => 1]],
            ],
        ],
    ];

    expect(mergedSeverityCounts($report))->toBe([
        'critical' => 2,
        'high' => 1,
        'medium' => 2,
        'low' => 1,
        'unknown' => 1,
    ]);
});

it('is all zeroes when the report has no packages or platform data at all', function () {
    expect(mergedSeverityCounts([]))->toBe(['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0]);
});

// =========================================================================
// statuses()
// =========================================================================

it('includes the new Incompatible-version status alongside Healthy/Unreachable/Disabled', function () {
    $statuses = Monitor::statuses();

    expect(array_keys($statuses))->toContain(Monitor::STATUS_INCOMPATIBLE);
    expect($statuses[Monitor::STATUS_INCOMPATIBLE]['color'])->not->toBe($statuses[Monitor::STATUS_UNREACHABLE]['color']);
});
