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

use nystudio107\pluginvite\helpers\FileHelper;
use nystudio107\pluginvite\services\VitePluginService;

/**
 * Class HarbourViteService
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class HarbourViteService extends VitePluginService {
    protected const MANIFEST_FILE_NAME = '.vite/manifest.json';

    /**
     * @return void
     */
    public function init(): void {
        parent::init();

        if ($this->assetClass) {
            $bundle = new $this->assetClass();
            $this->manifestPath = FileHelper::createUrl($bundle->sourcePath, static::MANIFEST_FILE_NAME);
        }
    }
}
