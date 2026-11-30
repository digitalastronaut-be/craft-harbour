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

namespace digitalastronaut\craftharbour;

use Craft;
use craft\base\Model;
use craft\base\Plugin;
use craft\helpers\UrlHelper;

use digitalastronaut\craftharbour\models\Settings;
use digitalastronaut\craftharbour\services\ServicesTrait;

/**
 * Class Harbour
 *
 * @method static Harbour getInstance()
 * @method Settings getSettings()
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class Harbour extends Plugin {
    use ServicesTrait;
    use PluginTrait;

    /**
     * Every Bouy `bouy.apiVersion` (see Bouy's `Bouy::API_VERSION`/
     * `StatusService::getReport()`) this Harbour's parsing code can safely
     * interpret — checked by `helpers\ApiCompatibility::isSupported()`,
     * the one gate `PollingService::poll()` runs every report through
     * before trusting its shape. Each entry is the full `x.y.z` string a
     * Bouy might report, matched exactly (not as a semver range) — see
     * `contracts/bouy-harbour/README.md` at the repo root for the bump
     * policy: list more than one version here only for the overlap window
     * while some monitored sites haven't upgraded Bouy yet.
     */
    public const array SUPPORTED_BOUY_API_VERSIONS = ['1.0.0'];

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;
    public bool $hasReadOnlyCpSettings = true;

    /**
     * @return void
     */
    public function init(): void {
        parent::init();

        $this->registerEvents();
    }

    /**
     * @return array|null
     */
    public function getCpNavItem(): ?array {
        $nav = parent::getCpNavItem();

        $pluginName = $this->getSettings()->pluginName;

        if ($pluginName !== '') $nav['label'] = $pluginName;
        $nav['url'] = 'harbour';
        $nav['icon'] = '@digitalastronaut/craftharbour/web/assets/icons/anchor.svg';

        if (Craft::$app->getUser()->checkPermission('harbour:manage-monitors')) {
            $nav['subnav']['monitors'] = [
                'label' => Craft::t('harbour', 'Monitors'),
                'url' => 'harbour/monitors',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin()) {
            $nav['subnav']['settings'] = [
                'label' => Craft::t('harbour', 'Settings'),
                'url' => 'harbour/settings',
            ];
        }

        return $nav;
    }

    /**
     * @return mixed
     */
    public function getSettingsResponse(): mixed {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('harbour/settings'));
    }

    /**
     * @return Model|null
     */
    protected function createSettingsModel(): ?Model {
        return Craft::createObject(Settings::class);
    }
}
