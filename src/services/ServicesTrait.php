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

use craft\helpers\App;

use digitalastronaut\craftharbour\web\assets\admin\AdminAssetBundle;

use nystudio107\pluginvite\services\VitePluginService;

/**
 * Class ServicesTrait
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
trait ServicesTrait {
    /**
     * @return array
     */
    public static function config(): array {
        return [
            'components' => [
                'diagnostics' => DiagnosticsService::class,
                'digest' => DigestService::class,
                'downtime' => DowntimeService::class,
                'maintenanceEvents' => MaintenanceEventsService::class,
                'packages' => PackagesService::class,
                'platform' => PlatformService::class,
                'polling' => PollingService::class,
                'requestVolume' => RequestVolumeService::class,
                'responseTime' => ResponseTimeService::class,
                'vite' => [
                    'class' => HarbourViteService::class,
                    'assetClass' => AdminAssetBundle::class,
                    'useForAllRequests' => true,
                    'pluginDevServerEnvVar' => 'HARBOUR_VITE_DEVSERVER',
                    'useDevServer' => true,
                    'checkDevServer' => true,
                    'devServerInternal' => 'http://localhost:3006',
                    'devServerPublic' => App::env('PRIMARY_SITE_URL') . ':3007',
                    'errorEntry' => 'src/web/assets/admin/admin.js',
                ],
            ],
        ];
    }

    /**
     * @return DiagnosticsService
     */
    public function getDiagnostics(): DiagnosticsService {
        return $this->get('diagnostics');
    }

    /**
     * @return DigestService
     */
    public function getDigest(): DigestService {
        return $this->get('digest');
    }

    /**
     * @return DowntimeService
     */
    public function getDowntime(): DowntimeService {
        return $this->get('downtime');
    }

    /**
     * @return MaintenanceEventsService
     */
    public function getMaintenanceEvents(): MaintenanceEventsService {
        return $this->get('maintenanceEvents');
    }

    /**
     * @return PackagesService
     */
    public function getPackages(): PackagesService {
        return $this->get('packages');
    }

    /**
     * @return PlatformService
     */
    public function getPlatform(): PlatformService {
        return $this->get('platform');
    }

    /**
     * @return PollingService
     */
    public function getPolling(): PollingService {
        return $this->get('polling');
    }

    /**
     * @return RequestVolumeService
     */
    public function getRequestVolume(): RequestVolumeService {
        return $this->get('requestVolume');
    }

    /**
     * @return ResponseTimeService
     */
    public function getResponseTime(): ResponseTimeService {
        return $this->get('responseTime');
    }

    /**
     * @return VitePluginService
     */
    public function getVite(): VitePluginService {
        return $this->get('vite');
    }
}
