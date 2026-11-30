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

use digitalastronaut\craftharbour\elements\Monitor;

use yii\base\NotSupportedException;

/**
 * Class MonitorUptimeField
 *
 * Renders only markup — no data baked in at render time, same reasoning
 * `MonitorResponseTimeChartsField`'s own docblock gives for its charts:
 * Harbour holds no downtime history of its own to bake in, only Bouy's
 * `bouy_downtime` does. `admin.js`'s `initUptimeField()` fetches the
 * picked range from `MonitorsController::actionDowntimeStats()` (stat
 * tiles + outage list) and `actionUptimeHeatmap()` (the calendar) on
 * mount and on every picker change, both of which read through
 * `Harbour::getInstance()->getDowntime()`'s short-TTL cache in front of
 * a live call to Bouy.
 *
 * Deliberately its own tab rather than folded into "Performance" or
 * "Error monitoring": uptime answers "was this monitor reachable at
 * all," a different question from "how fast" (Performance) or "which
 * bugs fired" (Error monitoring) — the same distinction that drove
 * reporting connectivity outages through their own table (`bouy_downtime`)
 * instead of merging them into Bouy's incidents in the first place.
 *
 * Three pieces, top to bottom:
 *  - Four stat tiles (uptime %, total outages, average/longest outage
 *    duration) — see `statTilesHtml()`.
 *  - A calendar heatmap, one cell per day, colored by that day's uptime
 *    % (see `admin.js`'s `uptimeHeatmapColor()`/`updateUptimeHeatmapChart()`)
 *    — the classic "status page" visual, built from the exact same
 *    calendar-chart machinery the incidents/response-time heatmaps
 *    already use.
 *  - A plain outage list (not a `Craft.VueAdminTable` — outage volume is
 *    low enough that search/pagination would be overkill), one row per
 *    outage with its real (unclamped) duration and `initialFailureStage
 *    → failureStage` when the cause shifted mid-outage.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorUptimeField extends FieldLayoutElement {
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

        $label = Html::tag('div', Html::tag('label', Craft::t('harbour', 'Uptime')), ['class' => 'heading']);

        $picker = Craft::$app->getView()->renderTemplate('harbour/components/_dateRangeField.twig', [
            'id' => 'uptime-range-' . $element->id,
        ]);

        $statTiles = $this->statTilesHtml();

        $heatmapTitle = Html::tag('h2', Craft::t('harbour', 'Daily uptime'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $heatmapChart = Html::tag('div', '', [
            'class' => 'harbour-uptime-heatmap-chart',
            'data-uptime-heatmap-chart' => true,
            'style' => 'height:216px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Daily uptime percentage'),
        ]);
        $heatmapChart = Html::tag('div', $heatmapChart, ['class' => 'harbour-chart-frame harbour-heatmap-chart-scroll']);

        $outageListTitle = Html::tag('h2', Craft::t('harbour', 'Outages'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);
        $outageList = Html::tag('div', '', ['class' => 'harbour-outage-list', 'data-outage-list' => true]);

        $body = Html::tag('div', $picker . $statTiles
            . $heatmapTitle . $heatmapChart
            . $outageListTitle . $outageList, [
            'data-uptime-field' => true,
            'data-element-id' => $element->id,
        ]);

        return Html::tag('div', $label . $body, ['class' => 'field']);
    }

    /**
     * Four empty stat tiles — uptime %, total outages (with total
     * downtime bracketed onto that same tile, e.g. "3 (47m)"), average
     * outage duration, longest outage — filled in by `admin.js`'s
     * `updateUptimeStatTiles()` from `MonitorsController::
     * actionDowntimeStats()`'s response.
     *
     * @return string
     */
    private function statTilesHtml(): string {
        $tile = fn(string $stat, string $label): string => Html::tag(
            'div',
            Html::tag('div', '—', ['class' => 'harbour-stat-value', 'data-stat' => $stat])
                . Html::tag('div', Craft::t('harbour', $label), ['class' => 'harbour-stat-label']),
            ['class' => 'harbour-stat-tile'],
        );

        return Html::tag('div', implode('', [
            $tile('uptime', 'Uptime'),
            $tile('totalOutages', 'Total outages'),
            $tile('avgOutageDuration', 'Avg. outage duration'),
            $tile('longestOutageDuration', 'Longest outage'),
        ]), ['class' => 'harbour-stat-row', 'data-uptime-stats' => true]);
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
