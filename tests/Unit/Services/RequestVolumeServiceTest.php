<?php

use Carbon\Carbon;
use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\services\RequestVolumeService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Same consumer-contract shape as `ResponseTimeServiceTest` -- see that
 * file's own docblock for why this exercises `fetch()` via reflection
 * (bypassing `getSeries()`'s cache wrapper) against the literal
 * `contracts/bouy-harbour/v1/request-volume.example.json` fixture.
 */
function fetchRequestVolume(RequestVolumeService $service, Monitor $monitor): ?array {
    $method = new ReflectionMethod(RequestVolumeService::class, 'fetch');

    return $method->invoke($service, $monitor, Carbon::now()->subHours(24), Carbon::now());
}

function requestVolumeMonitor(): Monitor {
    $monitor = newMonitor();
    $monitor->baseUrl = 'https://monitored.example.com';

    return $monitor;
}

it('parses Bouy\'s real request-volume shape into the same keys the chart reads', function () {
    $service = new RequestVolumeService();
    $service->guzzleClient = mockGuzzleClient([contractExampleRaw('request-volume')]);

    $result = fetchRequestVolume($service, requestVolumeMonitor());

    assertMatchesContractSchema($result, 'request-volume');
    expect($result['buckets'])->toBe(contractExample('request-volume')['buckets']);
});

it('still returns an array when a bucket is missing requestsPerMinute, rather than throwing', function () {
    $degraded = contractExample('request-volume');
    unset($degraded['buckets'][0]['requestsPerMinute']);

    $service = new RequestVolumeService();
    $service->guzzleClient = mockGuzzleClient([$degraded]);

    $result = fetchRequestVolume($service, requestVolumeMonitor());

    expect($result)->toBeArray();
    expect($result['buckets'][0])->not->toHaveKey('requestsPerMinute');
});

it('returns null when the response body isn\'t valid JSON at all', function () {
    $service = new RequestVolumeService();
    $service->guzzleClient = mockGuzzleClient([new Response(200, [], 'not json')]);

    expect(fetchRequestVolume($service, requestVolumeMonitor()))->toBeNull();
});

it('returns null, not an exception, when the request itself fails (monitor unreachable)', function () {
    $service = new RequestVolumeService();
    $service->guzzleClient = mockGuzzleClient([
        new ConnectException('Could not resolve host', new Request('GET', 'https://monitored.example.com')),
    ]);

    expect(fetchRequestVolume($service, requestVolumeMonitor()))->toBeNull();
});

it('sends the resolved start/end as ISO 8601 query params', function () {
    $service = new RequestVolumeService();
    $service->guzzleClient = mockGuzzleClient([contractExampleRaw('request-volume')], $history);

    fetchRequestVolume($service, requestVolumeMonitor());

    $query = [];
    parse_str($history[0]['request']->getUri()->getQuery(), $query);

    expect($query)->toHaveKeys(['start', 'end']);
});
