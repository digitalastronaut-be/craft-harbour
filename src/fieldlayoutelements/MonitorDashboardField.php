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
use craft\helpers\UrlHelper;

use digitalastronaut\craftharbour\elements\Monitor;

use yii\base\NotSupportedException;

/**
 * Class MonitorDashboardField
 *
 * The Monitor edit screen's "Dashboard" tab: four tiles linking out to
 * each chart area's own standalone page (`MonitorsController::
 * actionSoftware()`/`actionUptime()`/`actionIncidents()`/
 * `actionPerformance()`) rather than rendering any of them inline — see
 * `Monitor::getFieldLayout()`'s own docblock for why that split exists.
 *
 * Each tile's subtitle reads straight off data already on the hydrated
 * `Monitor` element (`getStatus()`) or one cheap lazy-loaded single-row
 * query away (`getLastReport()`/`getLastIncidents()`, see those methods'
 * own docblocks) — never a live call to Bouy — so this tab stays the
 * cheapest page in the plugin to load, the opposite of the tab it
 * replaces.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorDashboardField extends FieldLayoutElement {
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

        $tiles = implode('', [
            $this->tileHtml($element, 'software', Craft::t('harbour', 'Software'), $this->softwareSubtitle($element)),
            $this->tileHtml($element, 'uptime', Craft::t('harbour', 'Uptime'), $this->uptimeSubtitle($element)),
            $this->tileHtml($element, 'incidents', Craft::t('harbour', 'Error monitoring'), $this->incidentsSubtitle($element)),
            $this->tileHtml($element, 'performance', Craft::t('harbour', 'Performance'), Craft::t('harbour', 'Response times & latency')),
        ]);

        $this->registerCss();

        return Html::tag('div', $tiles, ['class' => 'harbour-dashboard-tiles']);
    }

    /**
     * Registered directly, rather than added to `admin.scss`, so the
     * Dashboard tab never has to load the Vite-bundled `admin.js`/
     * `admin.scss` entry (ECharts and all) just to style four plain
     * links — the whole point of splitting the chart tabs out to their
     * own pages in the first place. See `MonitorSoftwareField::
     * registerAdminTableJs()` for the same one-off-registration approach
     * on the JS side.
     *
     * @return void
     */
    private function registerCss(): void {
        Craft::$app->getView()->registerCss(<<<CSS
            .harbour-dashboard-tiles {
                display: flex;
                flex-wrap: wrap;
                gap: var(--s, 8px);
            }
            .harbour-dashboard-tile,
            .harbour-dashboard-tile:hover,
            .harbour-dashboard-tile:focus-visible {
                text-decoration: none;
            }
            .harbour-dashboard-tile {
                flex: 1 1 200px;
                min-width: 160px;
                box-sizing: border-box;
                padding: var(--m, 14px) var(--l, 18px);
                border: 1px solid var(--hairline-color);
                border-radius: var(--medium-border-radius, 6px);
                transition: border-color 0.1s ease-out;
            }
            .harbour-dashboard-tile:hover,
            .harbour-dashboard-tile:focus-visible {
                border-color: var(--dark-hairline-color);
            }
            .harbour-dashboard-tile-title {
                font-size: 15px;
                font-weight: 600;
                color: var(--text-color);
            }
            .harbour-dashboard-tile-subtitle {
                margin-top: 2px;
                color: var(--medium-text-color);
                font-size: 12px;
            }
            CSS);
    }

    /**
     * @param Monitor $monitor
     * @param string $slug Matches one of the `harbour/monitors/<elementId>/<slug>` routes in `PluginTrait::registerCpRoutes()`.
     * @param string $title Already-translated.
     * @param string $subtitle Already-translated.
     * @return string
     */
    private function tileHtml(Monitor $monitor, string $slug, string $title, string $subtitle): string {
        return Html::a(
            Html::tag('div', Html::encode($title), ['class' => 'harbour-dashboard-tile-title'])
                . Html::tag('div', Html::encode($subtitle), ['class' => 'harbour-dashboard-tile-subtitle']),
            UrlHelper::cpUrl("harbour/monitors/{$monitor->id}/{$slug}"),
            ['class' => 'harbour-dashboard-tile'],
        );
    }

    /**
     * @param Monitor $monitor
     * @return string
     */
    private function softwareSubtitle(Monitor $monitor): string {
        $phpVersion = $monitor->getLastReport()['phpVersion'] ?? null;

        return $phpVersion !== null
            ? Craft::t('harbour', 'PHP {version}', ['version' => $phpVersion])
            : Craft::t('harbour', 'Not yet checked');
    }

    /**
     * @param Monitor $monitor
     * @return string
     */
    private function uptimeSubtitle(Monitor $monitor): string {
        return Monitor::statuses()[$monitor->getStatus()]['label'] ?? Craft::t('harbour', 'Unknown');
    }

    /**
     * Hand-picked singular/plural phrasing, not ICU `{count, plural, ...}`
     * message syntax — same convention the rest of this plugin's
     * translation strings already use, since each form then gets its own
     * `Craft::t()` lookup key instead of one that silently never matches a
     * translation entry when `intl` isn't available.
     *
     * @param Monitor $monitor
     * @return string
     */
    private function incidentsSubtitle(Monitor $monitor): string {
        $count = count($monitor->getLastIncidents() ?? []);

        if ($count === 0) return Craft::t('harbour', 'No incidents');

        return $count === 1
            ? Craft::t('harbour', '1 incident')
            : Craft::t('harbour', '{count} incidents', ['count' => $count]);
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
