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
 * Class MonitorResponseTimeChartsField
 *
 * Renders only markup: five empty charts plus the `Craft.ui.
 * createDateRangePicker()`-backed period picker (`_dateRangeField.twig`,
 * ported from `qr-payments`' own ported-from-Commerce version). No data
 * is baked in at render time — Harbour holds no response-time history of
 * its own to bake in. `admin.js` fetches the picked range from
 * `MonitorsController::actionResponseTimeSeries()` on mount and on every
 * picker change, which itself reads from `ResponseTimeService`'s
 * short-TTL cache in front of a live call to Bouy.
 *
 * The "Request components" chart breaks that same response down into
 * the Navigation Timing API phases Bouy's RUM beacon reports as their
 * own `leg`s — DNS lookup, TCP connect, TLS handshake, server response
 * (`ttfb`), content download, and DOM processing — stacked so their
 * sum reads as the page's overall load time. Filled in by
 * `actionResponseTimeSeries()`'s `components` key, a handful of
 * further independent per-leg fetches alongside the chart above.
 *
 * The "Request volume" chart is a different metric entirely — Bouy's
 * `RequestVolumeService`, counting document requests PHP actually
 * handled, not a navigation-timing leg — served by its own
 * `MonitorsController::actionRequestVolumeSeries()`/endpoint, but driven
 * by this same picker/listener rather than one of its own: one line for
 * what Bouy's origin actually saw, one dashed estimate of the total
 * including whatever an edge cache served without PHP ever running,
 * extrapolated from that same response's `cacheHit` ratio.
 *
 * Four stat tiles sit above the response-time chart — cache hit ratio,
 * P50, P90, P99 — filled in by that same `actionResponseTimeSeries()`
 * response (see `admin.js`'s `updateResponseTimeStatTiles()`): the
 * percentiles are `buildLatencyDistribution()`'s own `p50Ms`/`p90Ms`/
 * `p99Ms`, already computed there for the distribution chart's markers,
 * and the cache-hit ratio is a second, independent fetch of Bouy's
 * `cacheHit` leg (see that leg's own docblock on Bouy's `ResponseTimeService::
 * LEG_BIN_EDGES_MS` for why its `avgMs` doubles as a 0–1 ratio).
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorResponseTimeChartsField extends FieldLayoutElement {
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

        $label = Html::tag('div', Html::tag('label', Craft::t('harbour', 'Response times')), ['class' => 'heading']);

        $picker = Craft::$app->getView()->renderTemplate('harbour/components/_dateRangeField.twig', [
            'id' => 'response-time-range-' . $element->id,
        ]);

        $statTiles = $this->statTilesHtml();

        $heatmapTitle = Html::tag('h2', Craft::t('harbour', 'Daily average'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $heatmapChart = Html::tag('div', '', [
            'class' => 'harbour-response-time-heatmap-chart',
            'data-response-time-heatmap-chart' => true,
            'style' => 'height:216px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Daily average response time'),
        ]);
        $heatmapChart = Html::tag('div', $heatmapChart, ['class' => 'harbour-chart-frame harbour-heatmap-chart-scroll']);

        $timeTitle = Html::tag('h2', Craft::t('harbour', 'Response time'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $timeChart = Html::tag('div', '', [
            'class' => 'harbour-response-time-chart harbour-chart-frame',
            'data-response-time-chart' => true,
            'style' => 'height:280px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Response time'),
        ]);

        $componentsTitle = Html::tag('h2', Craft::t('harbour', 'Request components'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $componentsChart = Html::tag('div', '', [
            'class' => 'harbour-response-time-components-chart harbour-chart-frame',
            'data-response-time-components-chart' => true,
            'style' => 'height:300px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Breakdown of response time by navigation-timing component'),
        ]);

        $requestVolumeTitle = Html::tag('h2', Craft::t('harbour', 'Request volume'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $requestVolumeChart = Html::tag('div', '', [
            'class' => 'harbour-request-volume-chart harbour-chart-frame',
            'data-request-volume-chart' => true,
            'style' => 'height:280px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Requests per minute'),
        ]);

        $distributionTitle = Html::tag('h2', Craft::t('harbour', 'Latency distribution'), ['style' => 'margin:var(--xl, 24px) 0 var(--s, 8px);']);

        $distributionChart = Html::tag('div', '', [
            'class' => 'harbour-response-time-distribution-chart harbour-chart-frame',
            'data-response-time-distribution-chart' => true,
            'style' => 'height:200px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Distribution of response times'),
        ]);

        $body = Html::tag('div', $picker . $statTiles
            . $timeTitle . $timeChart
            . $componentsTitle . $componentsChart
            . $requestVolumeTitle . $requestVolumeChart
            . $distributionTitle . $distributionChart
            . $heatmapTitle . $heatmapChart, [
            'data-response-time-field' => true,
            'data-element-id' => $element->id,
        ]);

        return Html::tag('div', $label . $body, ['class' => 'field']);
    }

    /**
     * No data baked in at render time, same reasoning the charts
     * themselves use — `admin.js`'s `updateResponseTimeStatTiles()`
     * fills these in from `actionResponseTimeSeries()`'s response on
     * every load/date-range change. Reuses the exact same `.harbour-stat-*`
     * classes `MonitorIncidentsField::statTilesHtml()` already defined —
     * generic enough (no `-incident-`/`-response-time-` in the names) to
     * cover both without any new CSS.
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
            $tile('cacheHit', 'Cache hit ratio'),
            $tile('p50', 'P50'),
            $tile('p90', 'P90'),
            $tile('p99', 'P99'),
        ]), ['class' => 'harbour-stat-row', 'data-response-time-stats' => true]);
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
