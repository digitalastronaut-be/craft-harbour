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

namespace digitalastronaut\craftharbour\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldLayoutElement;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\assets\admintable\AdminTableAsset;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;

use yii\base\NotSupportedException;

/**
 * Class MonitorSoftwareField
 *
 * The "Software" tab: a PHP/database platform summary, followed by one
 * `Craft.VueAdminTable` per ecosystem (Composer, npm) listing this site's
 * installed packages. Replaces the previous split between a dedicated
 * "Software" tab (Craft/PHP/plugin versions, via Craft's own `Updates`
 * service) and a separate "Dependencies" tab (composer/npm packages, via
 * OSV/Packagist/npm) — every Craft plugin is *also* a composer package, so
 * that split used to show each one twice, with two separately-sourced
 * "latest version" numbers that weren't guaranteed to agree.
 *
 * Craft CMS and every plugin now appear as ordinary rows within the
 * Composer table instead: Bouy's `PackagesService::refresh()` merges
 * Craft's own update feed (critical flag, pending release) directly onto
 * the matching composer package row before either table is ever drawn —
 * see that method's docblock, and `StatusService::updatesByPackageName()`
 * for the join (`$plugin->packageName`).
 *
 * Transitive dependencies never get their own row in either table — only a
 * `transitiveDependencyCount` on their direct parent (computed from the
 * lockfile's own require graph, see Bouy's `PackagesService::
 * buildRequireGraph()`) — so every row shown is something a human can
 * actually act on.
 *
 * PHP/database version is no longer read off `Monitor::$lastReport` —
 * see `platformTableHtml()`'s own docblock: it's now a live table
 * (end-of-life status + known-vulnerability counts, from Bouy's
 * `bouy_platform_reports`) rather than the two bare version strings the
 * old inline `dl.meta` box showed. The two package tables stay on-demand,
 * sourced from Bouy's `actions/bouy/packages` endpoint through
 * `PackagesService`'s own hour-long cache (see that class's docblock):
 * the full package list is only ever looked at from this one tab, not
 * needed by the element index, so it's never eagerly stored on the
 * `Monitor` row the way `lastReport`/`lastIncidents` are.
 *
 * Both tables render as a `Craft.VueAdminTable` in **API mode**, same
 * reasoning as `MonitorIncidentsField` — search/sort/pagination all need
 * the table to re-fetch, which only API mode supports, so row-building/
 * filtering/sorting live in `MonitorsController::actionPackages()` rather
 * than here.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorSoftwareField extends FieldLayoutElement {
    /**
     * @return string
     * @throws NotSupportedException always, this element isn't user-configurable.
     */
    public function selectorHtml(): string {
        throw new NotSupportedException(sprintf('%s should not be included in user-modifiable field layouts.', self::class));
    }

    /**
     * @param ElementInterface|null $element
     * @param bool $static
     * @return string|null
     */
    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string {
        if (!$element instanceof Monitor || !$element->id) return null;

        // No page-level "Software" heading repeated here — the Software
        // page's own `title` (`_monitor-software.twig`) already says
        // that, right above where this renders.

        // `$maintenanceSection` is rendered first, ahead of everything
        // else — "when did this last change" is the more useful thing to
        // see before "what's currently installed". `$platform` goes
        // last, after the package tables (see the final `return` below)
        // — both render unconditionally in both branches here regardless
        // of order: neither depends on `$report` at all
        // (`$maintenanceSection`'s data comes from Bouy's
        // `bouy_maintenance_events`, `$platform`'s from Bouy's
        // `bouy_platform_reports` — both separate endpoints, fetched live
        // by `admin.js`), so there's no reason to withhold either just
        // because the last status poll hasn't landed yet. Only the
        // Composer/npm package tables actually need `$report`.
        $maintenanceSection = $this->maintenanceChartHtml($element);

        $platform = $this->platformTableHtml($element);

        $report = $element->getLastReport();

        if ($report === null) {
            return $maintenanceSection . Html::tag('div', Html::tag('p', Craft::t('harbour', 'Not yet checked.'), ['class' => 'zilch small']), ['class' => 'field']) . $platform;
        }

        $composerContainerId = 'harbour-composer-vue-admin-table';
        $npmContainerId = 'harbour-npm-vue-admin-table';

        // `Craft.VueAdminTable` calls Vue 2's `$mount()` on
        // `#harbour-composer-vue-admin-table`, which *replaces that exact
        // element* with its own rendered root once mounted — standard
        // Vue 2 behavior, not something a setting can turn off. Any
        // style/class put directly on that div is gone the moment the
        // table mounts, which is why padding there never showed up. The
        // id has to stay on the element the table mounts into, so the
        // padding instead goes on a stable wrapper *around* it, one Vue
        // never touches.
        $composerSection = Html::tag('h2', Craft::t('harbour', 'Composer'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);'])
            . Html::tag('div', Html::tag('div', '', ['id' => $composerContainerId]), ['style' => 'padding-bottom:var(--xl, 24px) !important;']);

        $npmSection = Html::tag('h2', Craft::t('harbour', 'npm'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);'])
            . Html::tag('div', '', ['id' => $npmContainerId]);

        $this->registerAdminTableJs($element, $composerContainerId, 'Packagist', Craft::t('harbour', 'Search Composer packages'));
        $this->registerAdminTableJs($element, $npmContainerId, 'npm', Craft::t('harbour', 'Search npm packages'));

        return Html::tag('div', $maintenanceSection . $composerSection . $npmSection . $platform, ['class' => 'field']);
    }

    /**
     * "Maintenance" section: the "Maintenance" title above an empty
     * scatter-chart container — no data baked in at render time, same
     * reasoning as `MonitorResponseTimeChartsField`'s own charts:
     * `admin.js`'s `initMaintenanceField()` fetches the picked range from
     * `MonitorsController::actionMaintenanceEvents()` on mount and on
     * every picker change, which itself reads Bouy's `bouy_maintenance_events`
     * (one row per detected Craft/plugin/Composer/npm version bump) through
     * `MaintenanceEventsService`'s short-TTL cache.
     *
     * Unlike every other chart field here, the date-range picker that
     * drives this one isn't rendered inside this method at all — see
     * `maintenanceRangePickerHtml()`'s own docblock for where it actually
     * goes and why.
     *
     * @param Monitor $monitor
     * @return string
     */
    private function maintenanceChartHtml(Monitor $monitor): string {
        // No top margin — unlike every other `<h2>` section title on this
        // page, this is the very first element in the field body now
        // that the page-level "Software" heading is gone, so there's
        // nothing above it here for a gap to separate it from.
        $title = Html::tag('h2', Craft::t('harbour', 'Maintenance'), ['style' => 'margin:0 0 var(--s, 8px);']);

        $chart = Html::tag('div', '', [
            'class' => 'harbour-maintenance-chart harbour-chart-frame',
            'data-maintenance-chart' => true,
            // Tall enough for 4 category rows (`MAINTENANCE_CATEGORY_ORDER`
            // in `admin.js`) plus their labels and the x-axis — 120px was
            // sized for the single hidden lane this chart used to have.
            'style' => 'height:200px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Maintenance events over time'),
        ]);

        return Html::tag('div', $title . $chart, [
            'data-maintenance-field' => true,
            'data-element-id' => $monitor->id,
        ]);
    }

    /**
     * The Maintenance chart's date-range picker (same `_dateRangeField.twig`
     * every other chart field uses) — rendered into the Software page's
     * own action-button slot (`_monitor-software.twig`'s `actionButton`
     * block, via `MonitorsController::actionSoftware()`) instead of
     * inline within `maintenanceChartHtml()`'s own body, so it reads as a
     * page-level control next to the page title rather than something
     * buried inside one particular section.
     *
     * Because of that, its `harbour:dateRangeChange` event (dispatched
     * with `bubbles: true` in `_dateRangeField.twig`) no longer has
     * `[data-maintenance-field]` as an ancestor to bubble into — it lives
     * in the page header now, a separate branch of the DOM from
     * `#content` entirely. `admin.js`'s `initMaintenanceField()` listens
     * on `document` instead for exactly that reason; see that function's
     * own comment on why that's safe here (at most one Maintenance
     * picker ever exists per page).
     *
     * @param Monitor $monitor
     * @return string
     */
    public function maintenanceRangePickerHtml(Monitor $monitor): string {
        return Craft::$app->getView()->renderTemplate('harbour/components/_dateRangeField.twig', [
            'id' => 'maintenance-range-' . $monitor->id,
        ]);
    }

    /**
     * "Platform" section: a plain `<table class="data fullwidth">` — not
     * a `Craft.VueAdminTable` (there's never more than 2 rows here, so
     * none of that component's search/sort/pagination machinery is
     * worth the weight) — with just a header row server-side; `admin.js`'s
     * `initPlatformField()` fetches `MonitorsController::actionPlatform()`
     * on mount and fills in one row per component (PHP, and whichever
     * database engine this monitor's site actually runs), each already
     * carrying its end-of-life status and known-vulnerability counts as
     * computed by Bouy's `PlatformService::refresh()`. No date-range
     * picker — unlike the Maintenance chart, this is current-state only,
     * not a time series, so there's no range to pick.
     *
     * @param Monitor $monitor
     * @return string
     */
    private function platformTableHtml(Monitor $monitor): string {
        $title = Html::tag('h2', Craft::t('harbour', 'Platform'), ['style' => 'margin:48px 0 var(--s, 8px);']);

        $headerCells = implode('', array_map(
            fn(string $label): string => Html::tag('th', Craft::t('harbour', $label)),
            ['Component', 'Installed', 'Latest', 'Update', 'Support', 'Vulnerabilities'],
        ));

        $table = Html::tag(
            'table',
            Html::tag('thead', Html::tag('tr', $headerCells)) . Html::tag('tbody', ''),
            ['class' => ['data', 'fullwidth'], 'data-platform-table' => true],
        );

        return $title . Html::tag('div', $table, [
            'data-platform-field' => true,
            'data-element-id' => $monitor->id,
        ]);
    }

    /**
     * @param Monitor $monitor
     * @param string $containerId
     * @param string $ecosystem `Packagist` or `npm` — baked into this table's own `tableDataEndpoint`, matching `MonitorsController::actionPackages()`'s required `ecosystem` param.
     * @param string $searchPlaceholder
     * @return void
     */
    private function registerAdminTableJs(Monitor $monitor, string $containerId, string $ecosystem, string $searchPlaceholder): void {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(AdminTableAsset::class);

        $config = [
            'container' => "#{$containerId}",
            'fullPane' => false,
            'checkboxes' => false,
            'search' => true,
            'searchPlaceholder' => $searchPlaceholder,
            'perPage' => 10,
            'columns' => [
                ['name' => '__slot:title', 'title' => Craft::t('harbour', 'Package')],
                ['name' => 'version', 'title' => Craft::t('harbour', 'Version')],
                ['name' => 'latestVersion', 'title' => Craft::t('harbour', 'Latest version')],
                ['name' => 'vulnerabilities', 'title' => Craft::t('harbour', 'Vulnerabilities'), 'sortField' => true],
                ['name' => 'transitiveDependencies', 'title' => Craft::t('harbour', 'Sub-dependencies'), 'sortField' => true],
                ['name' => 'status', 'title' => Craft::t('harbour', 'Status'), 'sortField' => true],
            ],
            'tableDataEndpoint' => UrlHelper::actionUrl('harbour/monitors/packages', ['elementId' => $monitor->id, 'ecosystem' => $ecosystem]),
        ];

        $view->registerJs('new Craft.VueAdminTable(' . Json::encode($config) . ');');
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
