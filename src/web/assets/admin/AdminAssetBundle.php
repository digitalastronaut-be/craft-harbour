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

namespace digitalastronaut\craftharbour\web\assets\admin;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

/**
 * Class AdminAssetBundle
 *
 * Doesn't declare `$css`/`$js` itself — actually loading the built (or, in
 * dev mode, live) entry is `VitePluginService::register()`'s job, called
 * from `PluginTrait::registerCpAssets()`. This bundle's only purpose is to
 * give the Vite service a `sourcePath` to publish and resolve `/cpresources/`
 * URLs (manifest.json, hashed asset paths) against once built.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class AdminAssetBundle extends AssetBundle {
    /**
     * @return void
     */
    public function init(): void {
        $this->sourcePath = '@digitalastronaut/craftharbour/web/assets/dist';
        $this->depends = [CpAsset::class];

        parent::init();
    }
}
