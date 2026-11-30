<?php

use Carbon\Carbon;
use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\services\ResponseTimeService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Consumer-contract coverage: these feed `$service->fetch()` -- the one
 * method that actually makes the HTTP call -- the literal
 * `contracts/bouy-harbour/v1/response-times.example.json` fixture Bouy's own
 * producer test (`plugins/bouy/tests/Unit/...`) is written against, through
 * `ResponseTimeService::$guzzleClient`'s mock-client seam, and a few
 * deliberately degraded variants of it. This is what actually catches "Bouy
 * renamed/removed a key Harbour reads" -- a hand-rolled fixture here could
 * drift from Bouy's real shape without anyone noticing; this one can't,
 * since both sides read the same file.
 *
 * `getSeries()` itself (the public entry point) wraps this in
 * `Craft::$app->getCache()->getOrSet()`, which needs a booted Craft app --
 * out of reach here, and the reason this exercises `fetch()` directly via
 * reflection instead.
 */
function fetchResponseTimes(ResponseTimeService $service, Monitor $monitor, ?string $leg = null, ?string $source = null): ?array {
    $method = new ReflectionMethod(ResponseTimeService::class, 'fetch');

    return $method->invoke($service, $monitor, Carbon::now()->subHours(24), Carbon::now(), $leg, $source);
}

function responseTimesMonitor(): Monitor {
    $monitor = newMonitor();
    $monitor->baseUrl = 'https://monitored.example.com';

    return $monitor;
}

it('parses Bouy\'s real response-times shape into the same keys the chart reads', function () {
    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([contractExampleRaw('response-times')]);

    $result = fetchResponseTimes($service, responseTimesMonitor());

    assertMatchesContractSchema($result, 'response-times');
    expect($result['buckets'])->toBe(contractExample('response-times')['buckets']);
    expect($result['leg'])->toBe('fullLoad');
});

it('still returns an array when an optional-looking key is missing, rather than throwing', function () {
    $degraded = contractExample('response-times');
    unset($degraded['binEdgesMs']);

    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([$degraded]);

    $result = fetchResponseTimes($service, responseTimesMonitor());

    expect($result)->toBeArray();
    expect($result)->not->toHaveKey('binEdgesMs');
});

it('returns null when the response body isn\'t valid JSON at all', function () {
    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([new Response(200, [], 'not json')]);

    expect(fetchResponseTimes($service, responseTimesMonitor()))->toBeNull();
});

it('returns null when the response body decodes to something other than a JSON object/array', function () {
    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([new Response(200, [], 'true')]);

    expect(fetchResponseTimes($service, responseTimesMonitor()))->toBeNull();
});

it('returns null, not an exception, when the request itself fails (monitor unreachable)', function () {
    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([
        new ConnectException('Could not resolve host', new Request('GET', 'https://monitored.example.com')),
    ]);

    expect(fetchResponseTimes($service, responseTimesMonitor()))->toBeNull();
});

it('passes the requested leg/source through as query params', function () {
    $service = new ResponseTimeService();
    $service->guzzleClient = mockGuzzleClient([contractExampleRaw('response-times')], $history);

    fetchResponseTimes($service, responseTimesMonitor(), 'ttfb', 'synthetic');

    $query = [];
    parse_str($history[0]['request']->getUri()->getQuery(), $query);

    expect($query['leg'])->toBe('ttfb');
    expect($query['source'])->toBe('synthetic');
});
