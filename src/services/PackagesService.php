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

use Throwable;

/**
 * Class PackagesService
 *
 * Harbour owns no package/vulnerability data of its own: every call reads
 * straight through to Bouy's `actions/bouy/packages` endpoint, live — no
 * cache layer in front of it, so a newly-refreshed report on Bouy's side
 * (or a monitor's very first report, right after its first
 * `bouy/maintenance/refresh-dependencies` run) is reflected here
 * immediately rather than however long a stale cache entry happened to
 * have left to live.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class PackagesService extends Component {
    /**
     * @param Monitor $monitor
     * @return array{packages: array, refreshedAt?: string}|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getReport(Monitor $monitor): ?array {
        try {
            $response = Craft::createGuzzleClient()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/packages', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull dependency data for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
