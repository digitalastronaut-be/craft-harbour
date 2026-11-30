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
use Throwable;

/**
 * Class MaintenanceEventsService
 *
 * Harbour owns no maintenance-event history of its own — every version
 * bump (Craft core, a plugin, or a Composer/npm package) is detected and
 * stored on Bouy's `bouy_maintenance_events` (see that plugin's
 * `MaintenanceEventsService::recordIfChanged()`). This reads it back
 * through a short-TTL cache, same shape as `DowntimeService::getEpisodes()`.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MaintenanceEventsService extends Component {
    /**
     * Same duration, same reasoning, as `ResponseTimeService::CACHE_DURATION`.
     */
    private const CACHE_DURATION = 300;

    /**
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array<int, array{category: string, name: string, oldVersion: string, newVersion: string, detectedAt: string}>|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getEvents(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        $cacheKey = sprintf(
            'harbour_maintenance_events_%d_%s_%s',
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
            $response = Craft::createGuzzleClient()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/maintenance-events', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'query' => [
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                ],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $events = is_array($body) ? ($body['events'] ?? null) : null;

            return is_array($events) ? $events : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull maintenance events for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
