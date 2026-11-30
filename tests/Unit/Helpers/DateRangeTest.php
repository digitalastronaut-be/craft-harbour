<?php

use digitalastronaut\craftharbour\helpers\DateRange;

it('resolves today to [start of today, start of tomorrow)', function () {
    [$start, $end] = DateRange::resolve(DateRange::RANGE_TODAY);

    expect($start->isStartOfDay())->toBeTrue();
    expect($end->diffInDays($start))->toBe(1);
});

it('resolves past7Days to a 7-day window ending now', function () {
    [$start, $end] = DateRange::resolve(DateRange::RANGE_PAST_7_DAYS);

    expect($start->diffInDays($end))->toBe(7);
});

it('resolves custom to the given start/end dates, with the end date made exclusive', function () {
    [$start, $end] = DateRange::resolve(DateRange::RANGE_CUSTOM, '2026-01-01', '2026-01-10');

    expect($start->toDateString())->toBe('2026-01-01');
    // The end date is advanced to the start of the *next* day -- an
    // inclusive "through Jan 10" becomes an exclusive upper bound.
    expect($end->toDateString())->toBe('2026-01-11');
});

it('falls back to one year back from now when custom has no start/end at all', function () {
    [$start, $end] = DateRange::resolve(DateRange::RANGE_CUSTOM);

    expect($start->diffInYears($end))->toBe(1);
});

it('falls back to a fixed multi-year horizon for an unrecognized handle', function () {
    [$start, $end] = DateRange::resolve('not-a-real-handle');

    expect($start->diffInYears($end))->toBe(5);
});

it('lists every documented range handle', function () {
    expect(DateRange::handles())->toBe([
        DateRange::RANGE_ALL,
        DateRange::RANGE_TODAY,
        DateRange::RANGE_THIS_WEEK,
        DateRange::RANGE_THIS_MONTH,
        DateRange::RANGE_THIS_YEAR,
        DateRange::RANGE_PAST_7_DAYS,
        DateRange::RANGE_PAST_30_DAYS,
        DateRange::RANGE_PAST_90_DAYS,
        DateRange::RANGE_PAST_YEAR,
        DateRange::RANGE_CUSTOM,
    ]);
});
