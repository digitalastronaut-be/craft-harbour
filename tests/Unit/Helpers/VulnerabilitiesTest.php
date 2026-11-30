<?php

use digitalastronaut\craftharbour\helpers\Vulnerabilities;

/**
 * `rangeHtml()` is the one method on this class that doesn't call
 * `Harbour::getInstance()->registerSharedCss()` -- `summaryHtml()`/
 * `noneIndicatorHtml()` both do, which needs a real booted plugin instance
 * and so belongs in an integration/functional suite instead.
 */
function emptySeverityCounts(): array {
    return ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];
}

it('is blank when every tier is zero, including unknown', function () {
    expect(Vulnerabilities::rangeHtml(emptySeverityCounts()))->toBe('');
});

it('reports "unknown severity" when the only vulnerabilities present are unclassified', function () {
    $html = Vulnerabilities::rangeHtml([...emptySeverityCounts(), 'unknown' => 2]);

    expect($html)->toContain('unknown severity');
});

it('shows a single tier alone when the lowest and highest present tier are the same', function () {
    $html = Vulnerabilities::rangeHtml([...emptySeverityCounts(), 'high' => 3]);

    expect($html)->toContain('high');
    expect($html)->not->toContain('–');
});

it('shows a "lowest – highest" range when more than one tier is present', function () {
    $html = Vulnerabilities::rangeHtml([...emptySeverityCounts(), 'low' => 1, 'critical' => 1]);

    expect($html)->toContain('low');
    expect($html)->toContain('critical');
    expect($html)->toContain('–');
});

it('ignores the unknown tier when ranking the lowest/highest present severity', function () {
    // Only "high" and "unknown" are present -- the range should read just
    // "high" alone, not "high – unknown" (unknown isn't a point on the scale).
    $html = Vulnerabilities::rangeHtml([...emptySeverityCounts(), 'high' => 1, 'unknown' => 5]);

    expect($html)->toContain('high');
    expect($html)->not->toContain('–');
});
