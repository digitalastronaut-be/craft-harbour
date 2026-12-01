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
 * Class PlatformService
 *
 * Harbour owns no PHP/database platform-health data of its own: every
 * call reads straight through to Bouy's `actions/bouy/platform`
 * endpoint, live — no cache layer in front of it, same reasoning (and
 * same shape) as `PackagesService::getReport()` here: Bouy's own
 * single-row cache (`bouy_platform_reports`) already does that job, so a
 * freshly-run `bouy/maintenance/refresh-platform` is reflected here
 * immediately.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class PlatformService extends Component {
    /**
     * @param Monitor $monitor
     * @return array{components: array<int, array{product: string, label: string, installedVersion: string, latestVersion: string|null, latestPatchVersion: string|null, cycle: string|null, eol: string|false|null, status: string, vulnerabilities: array{count: int, criticalCount: int, highCount: int, mediumCount: int, lowCount: int, unknownCount: int}}>}|null `null` if Bouy couldn't be reached or returned something unparseable.
     */
    public function getReport(Monitor $monitor): ?array {
        try {
            $response = Craft::createGuzzleClient()->get(rtrim($monitor->baseUrl, '/') . '/actions/bouy/platform', [
                'headers' => ['Authorization' => 'Bearer ' . $monitor->getApiKey()],
                'timeout' => 10,
            ]);

            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : null;
        } catch (Throwable $e) {
            Craft::warning("Couldn't pull platform data for monitor {$monitor->id}: {$e->getMessage()}", __METHOD__);

            return null;
        }
    }
}
