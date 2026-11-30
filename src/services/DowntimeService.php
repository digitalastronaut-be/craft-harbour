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
use DateTime;
use DateTimeZone;
use Throwable;

/**
 * Class DowntimeService
 *
 * Harbour owns no downtime history of its own — completed outages live
 * on Bouy's `bouy_downtime` (reported there the moment `PollingService::
 * poll()` sees a monitor recover, see that class). This reads it back
 * through a short-TTL cache, same shape as `ResponseTimeService`, plus
 * the overlap/sum math the stat tiles need — ported verbatim from what
 * used to live on `Monitor` when outages were (briefly) embedded in
 * `$lastIncidents`, just taking the fetched episode list as a plain
 * parameter now instead of reading a cached property, since it depends
 * on a live HTTP fetch rather than something already sitting on the
 * element.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class DowntimeService extends Component {
    /**
     * Same duration, same reasoning, as `ResponseTimeService::CACHE_DURATION`.
     */
    private const CACHE_DURATION = 300;

    /**
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array<int, array{startedAt: string, endedAt: string, initialFailureStage: string, initialHttpStatus: int|null, failureStage: string, httpStatus: int|null, message: string|null}>|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getEpisodes(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        $cacheKey = sprintf(
            'harbour_downtime_%d_%s_%s',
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
     * `$episodes` filtered to the ones that overlap `[$start, $end)` at
     * all, each annotated with `durationSeconds` — that overlap's own
     * clamped length. Kept per-episode rather than only summed so a
     * caller can also count or average them (see `MonitorsController::
     * actionDowntimeStats()`).
     *
     * @param array $episodes As returned by `getEpisodes()`.
     * @param DateTime $start
     * @param DateTime $end
     * @return array<int, array{startedAt: string, endedAt: string, initialFailureStage: string, initialHttpStatus: int|null, failureStage: string, httpStatus: int|null, message: string|null, durationSeconds: int}>
     */
    public function episodesInRange(array $episodes, DateTime $start, DateTime $end): array {
        $result = [];

        foreach ($episodes as $episode) {
            $episodeStart = new DateTime($episode['startedAt'], new DateTimeZone('UTC'));
            $episodeEnd = new DateTime($episode['endedAt'], new DateTimeZone('UTC'));

            $overlapStart = max($episodeStart, $start);
            $overlapEnd = min($episodeEnd, $end);

            if ($overlapEnd <= $overlapStart) continue;

            $result[] = [...$episode, 'durationSeconds' => $overlapEnd->getTimestamp() - $overlapStart->getTimestamp()];
        }

        return $result;
    }

    /**
     * Uptime percentage over `[$start, $end)` — `100.0` for a zero-width
     * or inverted range, since there's no window to have been down in.
     *
     * @param array $episodes As returned by `getEpisodes()`.
     * @param DateTime $start
     * @param DateTime $end
     * @return float
     */
    public function uptimePercent(array $episodes, DateTime $start, DateTime $end): float {
        $rangeSeconds = $end->getTimestamp() - $start->getTimestamp();

        if ($rangeSeconds <= 0) return 100.0;

        $downtimeSeconds = min(
            array_sum(array_column($this->episodesInRange($episodes, $start, $end), 'durationSeconds')),
            $rangeSeconds,
        );

        return (1 - $downtimeSeconds / $rangeSeconds) * 100;
    }

    /**
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array|null
     */
    private function fetch(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        try {
            $response = Craft::createGuzzleClient()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/downtime', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'query' => [
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                ],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);
            $episodes = is_array($body) ? ($body['downtime'] ?? null) : null;

            return is_array($episodes) ? $episodes : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull downtime for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
