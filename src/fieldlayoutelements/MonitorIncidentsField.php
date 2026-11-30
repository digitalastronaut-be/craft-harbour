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

use yii\base\NotSupportedException;

/**
 * Class MonitorIncidentsField
 *
 * Read-only breakdown of `Monitor::$lastIncidents` — the raw payload
 * from Bouy's `actions/bouy/incidents` endpoint, as last written by
 * `PollingService::poll()`. Each row is one *distinct* bug (grouped by
 * exception class + file + line on the Bouy side, see Bouy's
 * `IncidentsService`), with an occurrence count rather than a row per
 * hit — replaces the old per-occurrence `MonitorAlertsField`/
 * `MonitorAlert` table entirely.
 *
 * Rendered as a `Craft.VueAdminTable` in **API mode** — search and
 * pagination both need the table to re-fetch, which only API mode
 * supports, so row-building and filtering live in
 * `MonitorsController::actionIncidentsTableData()` rather than here.
 * Clicking a row's exception class links through to
 * `MonitorsController::actionIncident()`, which shows that incident's
 * full message and stack trace.
 *
 * A calendar heatmap (plus the same `Craft.ui.createDateRangePicker()`-
 * backed period picker the Performance tab uses, see
 * `_dateRangeField.twig`) sits above the table so a spike in volume is
 * visible at a glance without reading every row — one cell per day,
 * colored by how that day's total occurrence count compares to the
 * worst day in range (color only, no in-cell number — see `admin.js`'s
 * `incidentHeatmapColor()`/`updateIncidentsHeatmapChart()`); hovering a
 * cell still shows the exact count and its top contributing exceptions.
 * A day with no occurrences still gets its own cell — the same muted
 * gray `MonitorResponseTimeChartsField`'s heatmap uses for "no data",
 * just labeled "No incidents" instead, since here zero really is a
 * (good) value rather than a gap in what's known. Its data comes from
 * `MonitorsController::actionIncidentsHeatmap()`, which sums every
 * incident's own `occurrenceTrend` over the picked range rather than
 * re-deriving anything from scratch.
 *
 * Connectivity outages (Bouy's `bouy_downtime`) have their own "Uptime"
 * tab (`MonitorUptimeField`) — this field is purely about Bouy-reported
 * application errors now, the two signals kept visually apart the same
 * way they're kept apart at the data layer.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorIncidentsField extends FieldLayoutElement {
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
        if (!$element instanceof Monitor) return null;

        $label = Html::tag('div', Html::tag('label', Craft::t('harbour', 'Incidents')), ['class' => 'heading']);

        if (empty($element->getLastIncidents())) {
            return Html::tag('div', $label . Html::tag('p', Craft::t('harbour', 'No incidents.'), ['class' => 'zilch small']), ['class' => 'field']);
        }

        $picker = Craft::$app->getView()->renderTemplate('harbour/components/_dateRangeField.twig', [
            'id' => 'incidents-range-' . $element->id,
        ]);

        $heatmapChart = Html::tag('div', '', [
            'class' => 'harbour-incidents-heatmap-chart',
            'data-incidents-heatmap-chart' => true,
            'style' => 'height:200px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Daily incident volume'),
        ]);
        $heatmapChart = Html::tag('div', $heatmapChart, [
            'class' => 'harbour-chart-frame harbour-heatmap-chart-scroll',
            // `margin-bottom` keeps the heatmap from sitting flush against
            // `Craft.VueAdminTable`'s own search bar immediately below it
            // — that component renders its own markup with no spacing of
            // its own above it to rely on.
            'style' => 'margin-top:var(--xl, 24px);margin-bottom:var(--xl, 24px);',
        ]);

        $containerId = 'harbour-incidents-vue-admin-table';

        // `Craft.VueAdminTable` is instantiated by `admin.js`'s
        // `initIncidentsField()`, not registered inline here — the table
        // needs to re-fetch with the *current* date range on every
        // request it makes (not just once at mount), which means its
        // `onQueryParams` callback has to close over state the date-range
        // picker updates at runtime. That can't be expressed in a config
        // object serialized once at render time, so this just hands the
        // rest of the config across as JSON and lets `admin.js` supply
        // `onQueryParams` itself.
        $tableContainer = Html::tag('div', '', [
            'id' => $containerId,
            'data-incidents-table-config' => Json::encode($this->adminTableConfig($element, $containerId)),
        ]);

        Craft::$app->getView()->registerAssetBundle(AdminTableAsset::class);

        // The table container lives inside this same `data-incidents-field`
        // wrapper (rather than as a sibling) so `admin.js`'s
        // `initIncidentsField()` can watch it for the rows
        // `Craft.VueAdminTable` renders in and out on every load, search,
        // and page change, and wire up each row's mini trend chart as it
        // appears — see that function's `MutationObserver`.
        $heatmapField = Html::tag('div', $picker . $heatmapChart . $tableContainer, [
            'data-incidents-field' => true,
            'data-element-id' => $element->id,
            'style' => 'margin-bottom:var(--m, 14px);',
        ]);

        return Html::tag('div', $label . $heatmapField, ['class' => 'field']);
    }

    /**
     * The config `admin.js` passes (plus its own `onQueryParams`) to
     * `new Craft.VueAdminTable(...)` — see `formHtml()`'s own docblock
     * on why this is handed over as JSON rather than registered inline.
     *
     * @param Monitor $monitor
     * @param string $containerId
     * @return array
     */
    private function adminTableConfig(Monitor $monitor, string $containerId): array {
        return [
            'container' => "#{$containerId}",
            'fullPane' => false,
            'checkboxes' => false,
            'search' => true,
            'searchPlaceholder' => Craft::t('harbour', 'Search incidents'),
            'perPage' => 10,
            'columns' => [
                // A regular column, not `__slot:title` (`Craft.VueAdminTable`'s
                // own title+link special column) — `incidentTitleCellHtml()`
                // needs to also show a truncated message underneath the
                // link, which that special slot has no room for.
                ['name' => 'title', 'title' => Craft::t('harbour', 'Exception'), 'dataClass' => 'harbour-incident-title'],
                ['name' => 'trend', 'title' => Craft::t('harbour', 'Trend'), 'dataClass' => 'harbour-incident-trend-cell'],
                // Unresolved/Resolved/Ignored — see `digitalastronaut\
                // craftharbour\helpers\IncidentResolutionStatus`. Ignored
                // is for a bug with no feasible fix (a DB transaction
                // failing once or twice a month, say) that shouldn't keep
                // reading as "unresolved" every time it recurs.
                ['name' => 'resolutionStatus', 'title' => Craft::t('harbour', 'Status'), 'sortField' => true],
                ['name' => 'occurrenceCount', 'title' => Craft::t('harbour', 'Events'), 'sortField' => true],
                ['name' => 'firstSeen', 'title' => Craft::t('harbour', 'Age'), 'sortField' => true],
                // Time to resolution — `resolvedAt` minus `firstOccurredAt`
                // (see `MonitorsController::timeToResolutionLabel()`).
                // Blank for any incident that isn't currently resolved,
                // which is most of them at any given moment: `resolvedAt`
                // only reflects a human having clicked "Resolve", and
                // clears again the moment the same bug reoccurs.
                ['name' => 'resolvedIn', 'title' => Craft::t('harbour', 'Resolved in'), 'sortField' => true],
                ['name' => 'lastSeen', 'title' => Craft::t('harbour', 'Last seen'), 'sortField' => true],
            ],
            'tableDataEndpoint' => UrlHelper::actionUrl('harbour/monitors/incidents-table-data', ['elementId' => $monitor->id]),
        ];
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
