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
 * Class RequestVolumeService
 *
 * Same shape as `ResponseTimeService` — Harbour holds no request-count
 * history of its own, so every call resolves the picked range and asks
 * Bouy's `actions/bouy/request-volume` for it through a short-TTL cache
 * rather than a database table.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class RequestVolumeService extends Component {
    private const CACHE_DURATION = 300;

    /**
     * Same test-only override as `ResponseTimeService::$guzzleClient` — see
     * that property's own docblock.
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
     * @param Carbon $start
     * @param Carbon $end
     * @return array{buckets: array, resolutionMinutes: int}|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getSeries(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        $cacheKey = sprintf(
            'harbour_requestvolume_%d_%s_%s',
            $monitor->id,
            $start->toIso8601String(),
            $end->toIso8601String(),
        );

        return Craft::$app->getCache()->getOrSet(
            $cacheKey,
            fn(): ?array => $this->fetch($monitor, $start, $end),
            self::CACHE_DURATION,
        );
    }

    /**
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array|null
     */
    private function fetch(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        try {
            $response = $this->client()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/request-volume', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'query' => [
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                ],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull request volume for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
