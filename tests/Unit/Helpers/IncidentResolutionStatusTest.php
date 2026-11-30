<?php

use craft\enums\Color;
use digitalastronaut\craftharbour\helpers\IncidentResolutionStatus;

it('lists unresolved, resolved, and ignored, in that order', function () {
    expect(IncidentResolutionStatus::handles())->toBe([
        IncidentResolutionStatus::UNRESOLVED,
        IncidentResolutionStatus::RESOLVED,
        IncidentResolutionStatus::IGNORED,
    ]);
});

it('colors resolved teal, ignored gray, and unresolved (or anything else) red', function () {
    expect(IncidentResolutionStatus::color(IncidentResolutionStatus::RESOLVED))->toBe(Color::Teal);
    expect(IncidentResolutionStatus::color(IncidentResolutionStatus::IGNORED))->toBe(Color::Gray);
    expect(IncidentResolutionStatus::color(IncidentResolutionStatus::UNRESOLVED))->toBe(Color::Red);
});

it('builds one {value, label} option per handle', function () {
    $options = IncidentResolutionStatus::options();

    expect($options)->toHaveCount(3);
    expect(array_column($options, 'value'))->toBe(IncidentResolutionStatus::handles());
});
