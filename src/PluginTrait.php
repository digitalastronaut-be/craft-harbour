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
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\services\Elements;
use craft\services\UserPermissions;
use craft\web\UrlManager;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\web\assets\admin\AdminAssetBundle;

use yii\base\Event;

/**
 * Class PluginTrait
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
trait PluginTrait {
    /**
     * @return void
     */
    protected function registerEvents(): void {
        $this->registerSharedEvents();

        if (Craft::$app->request->isCpRequest) $this->registerCpEvents();
    }

    /**
     * @return void
     */
    protected function registerSharedEvents(): void {
        $this->registerElementTypes();
    }

    /**
     * @return void
     */
    protected function registerElementTypes(): void {
        Event::on(
            Elements::class,
            Elements::EVENT_REGISTER_ELEMENT_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = Monitor::class;
            }
        );
    }

    /**
     * @return void
     */
    protected function registerCpEvents(): void {
        $this->registerPermissions();
        $this->registerCpRoutes();
    }

    /**
     * @return void
     */
    protected function registerPermissions(): void {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => 'Harbour',
                    'permissions' => [
                        'harbour:manage-monitors' => [
                            'label' => Craft::t('harbour', 'Manage monitors'),
                        ],
                    ],
                ];
            }
        );
    }

    /**
     * @return void
     */
    protected function registerCpRoutes(): void {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['harbour'] = 'harbour/monitors/index';
                $event->rules['harbour/settings'] = 'harbour/settings/index';
                $event->rules['harbour/monitors'] = 'harbour/monitors/index';
                $event->rules['harbour/monitors/test-connection'] = 'harbour/monitors/test-connection';
                $event->rules['harbour/monitors/<elementId:\d+>/incidents/<fingerprint:[0-9a-f]+>'] = 'harbour/monitors/incident';
                $event->rules['harbour/monitors/<elementId:\d+>/software'] = 'harbour/monitors/software';
                $event->rules['harbour/monitors/<elementId:\d+>/uptime'] = 'harbour/monitors/uptime';
                $event->rules['harbour/monitors/<elementId:\d+>/incidents'] = 'harbour/monitors/incidents';
                $event->rules['harbour/monitors/<elementId:\d+>/performance'] = 'harbour/monitors/performance';
                $event->rules['harbour/monitors/<elementId:\d+>'] = 'elements/edit';
            }
        );
    }

    /**
     * Registers `admin.scss` — a few KB of layout classes
     * (`.harbour-connection-status`, `.harbour-platform-info`,
     * `.harbour-stat-tile`, `.harbour-chart-frame`, etc.) shared by nearly
     * every Harbour CP page, including ones with no charts at all: the
     * Monitor edit screen's sidebar (`Monitor::getSidebarHtml()`, present
     * on both its Dashboard and Settings tabs) and the Software tile page
     * both use classes from here. Cheap enough to call liberally — unlike
     * `registerAdminAssets()`, this isn't the thing worth scoping away
     * from a page.
     *
     * Deliberately doesn't use `getVite()->register()` here — that method
     * (`nystudio107\pluginvite\services\ViteService::manifestRegister()` →
     * `ManifestHelper::extractManifestTags()`) always treats a manifest
     * entry's own output as a `<script type="module">` tag, and only
     * looks for *additional* CSS via a sibling `css` array — the case
     * where a JS entry imports a stylesheet. It never accounts for an
     * entry that's pure CSS to begin with (no JS at all, like this one,
     * see `vite.config.js`), so `register()` would emit a `<script>` tag
     * pointing at a `.css` file, which the browser can't parse as JS —
     * the stylesheet silently never applies. `asset()` resolves the
     * right compiled URL regardless of entry type (it's a plain
     * manifest/dev-server path lookup, not tag-type-aware), so this
     * registers that URL as a real stylesheet via Craft's own
     * `registerCssFile()` instead.
     *
     * @return void
     */
    public function registerSharedCss(): void {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(AdminAssetBundle::class);

        $view->registerCssFile(Harbour::getInstance()->getVite()->asset('src/web/assets/admin/admin.scss'));
    }

    /**
     * Registers the echarts-backed `admin.js` bundle (plus `registerSharedCss()`,
     * which its markup also relies on) — only called from the handful of
     * controller actions that actually render charts (`MonitorsController::
     * actionUptime()`/`actionIncidents()`/`actionPerformance()`/
     * `actionIncident()`), not globally on every CP page — this bundle is
     * still several hundred KB (mostly ECharts, even tree-shaken, see
     * `admin.js`'s own import block), and most CP pages, including the
     * Monitor edit screen's own Dashboard/Settings tabs and the Software
     * tab, have no use for it.
     *
     * @return void
     */
    public function registerAdminAssets(): void {
        $this->registerSharedCss();

        Craft::$app->getView()->registerAssetBundle(AdminAssetBundle::class);
        Harbour::getInstance()->getVite()->register('src/web/assets/admin/admin.js', false);
    }
}
