<?php

use digitalastronaut\craftharbour\helpers\PlatformSupport;

/**
 * Every case here uses `eol: false` deliberately -- a string `$eol` sends
 * `statusLineHtml()` through `DateTimeHelper::toDateTime()`'s default
 * system-timezone conversion, which needs a real `Craft::$app` this suite
 * never boots (see `durationDays()`'s own `$eol === false` short-circuit,
 * the one branch that skips it). The three status-phrase branches are still
 * fully exercised this way; only the duration text/color they'd otherwise
 * render alongside the phrase (`compactDuration()`/`durationHtml()`) isn't,
 * and belongs in a functional suite that boots a real app instead.
 */
it('reads "end of life" for a component whose status is eol', function () {
    $html = PlatformSupport::statusLineHtml(['status' => 'eol', 'eol' => false]);

    expect($html)->toContain('end of life');
});

it('reads "active support" for both the supported and endingSoon statuses', function () {
    expect(PlatformSupport::statusLineHtml(['status' => 'supported', 'eol' => false]))->toContain('active support');
    expect(PlatformSupport::statusLineHtml(['status' => 'endingSoon', 'eol' => false]))->toContain('active support');
});

it('reads "unknown support" with no duration at all when the status isn\'t recognized', function () {
    $html = PlatformSupport::statusLineHtml(['status' => null, 'eol' => false]);

    expect($html)->toContain('unknown support');
    expect($html)->not->toContain('harbour-platform-duration');
});
