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

use digitalastronaut\craftharbour\elements\Monitor;

use Carbon\Carbon;
use GuzzleHttp\Client;
use Throwable;

/**
 * Class ResponseTimeService
 *
 * Harbour owns no response-time history of its own — this reads straight
 * from Bouy's range-query endpoint (`actions/bouy/response-times`,
 * `ResponseTimeService::getReportForRange()` on Bouy's side) on every
 * call, through a short-TTL cache rather than a database table. That's
 * the deliberate distinction from the `harbour_monitor_response_time_buckets`
 * table this replaced: a TTL cache expires and regenerates on miss, so it
 * never accumulates regardless of how many distinct ranges get requested,
 * where that table just grew forever.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class ResponseTimeService extends Component {
    /**
     * Roughly Bouy's own poll cadence — long enough that the common,
     * heavily-revisited ranges (the default view, a just-picked preset)
     * don't re-hit Bouy on every page load, short enough that the
     * dashboard never feels far behind. A failed fetch (Bouy unreachable)
     * is cached too, for the same duration — deliberate: it stops a
     * flaky/down Bouy from being hammered by every repeat view rather
     * than being retried on a shorter cycle.
     */
    private const CACHE_DURATION = 300;

    /**
     * Overrides the Guzzle client {@see client()} returns — the one seam
     * this service's HTTP call runs through, so a test can hand it a
     * `GuzzleHttp\Handler\MockHandler`-backed client instead of actually
     * reaching out to a monitor's `baseUrl`. `null` (every real caller)
     * means {@see client()} falls back to `Craft::createGuzzleClient()`,
     * same as before this property existed.
     */
    public ?Client $guzzleClient = null;

    /**
     * @return Client
     */
    private function client(): Client {
        return $this->guzzleClient ??= Craft::createGuzzleClient();
    }

    /**
     * `$leg`/`$source` default to whatever Bouy's own endpoint defaults
     * to (`fullLoad`/`rum` — see Bouy's `ResponseTimeService::
     * DEFAULT_LEG`/`DEFAULT_SOURCE`) when omitted, so existing callers
     * that only ever asked for "the" response time keep seeing the same
     * kind of whole-page-view number, just now sourced from real
     * visitors' browsers instead of only PHP's own wall-clock time.
     *
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @param string|null $leg One of Bouy's `ResponseTimeService::LEG_BIN_EDGES_MS` keys.
     * @param string|null $source `'rum'` or `'synthetic'`.
     * @return array{buckets: array, resolutionMinutes: int, binEdgesMs: int[], leg: string, source: string}|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getSeries(Monitor $monitor, Carbon $start, Carbon $end, ?string $leg = null, ?string $source = null): ?array {
        $cacheKey = sprintf(
            'harbour_responsetimes_%d_%s_%s_%s_%s',
            $monitor->id,
            $start->toIso8601String(),
            $end->toIso8601String(),
            $leg ?? '-',
            $source ?? '-',
        );

        return Craft::$app->getCache()->getOrSet(
            $cacheKey,
            fn(): ?array => $this->fetch($monitor, $start, $end, $leg, $source),
            self::CACHE_DURATION,
        );
    }

    /**
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @param string|null $leg
     * @param string|null $source
     * @return array|null
     */
    private function fetch(Monitor $monitor, Carbon $start, Carbon $end, ?string $leg, ?string $source): ?array {
        try {
            $query = [
                'start' => $start->toIso8601String(),
                'end' => $end->toIso8601String(),
            ];

            if ($leg !== null) $query['leg'] = $leg;
            if ($source !== null) $query['source'] = $source;

            $response = $this->client()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/response-times', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'query' => $query,
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull response times for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
