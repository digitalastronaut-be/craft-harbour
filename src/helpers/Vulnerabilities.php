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

namespace digitalastronaut\craftharbour\helpers;

use Craft;
use craft\helpers\Html;

use digitalastronaut\craftharbour\Harbour;

/**
 * Class Vulnerabilities
 *
 * Shared rendering for every "vulnerability summary" cell this plugin
 * shows — the element index's own "Vulnerabilities" column
 * (`Monitor::vulnerabilitiesHtml()`) and the Software tab's per-row ones
 * (the Platform table's two rows, each package table's own rows — see
 * `MonitorsController::actionPlatform()`/`packageTableRow()`) all want
 * the exact same shape: a total, its severity range, a "Details" button
 * opening the slideout (`MonitorsController::actionVulnerabilities()`),
 * or a checkmark "none" when there's nothing to report. One place, so
 * none of them drift apart from each other.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class Vulnerabilities {
    /**
     * Ranked low-to-high — the order {@see rangeHtml()} walks to find
     * the lowest and highest severity tier actually present.
     * `'unknown'` is deliberately excluded: it's not a point on this
     * scale, just "couldn't be classified" (see `Bouy\PackagesService::
     * normalizeSeverity()`).
     */
    private const array SEVERITY_RANK = ['low', 'medium', 'high', 'critical'];

    /**
     * Tallies a raw per-vulnerability list — a composer/npm package's own
     * `vulnerabilities` array, each entry just `{severity: string|null}`
     * — into the same five-tier shape every other vulnerability count in
     * this plugin uses. `'moderate'` (OSV's own term) and `'medium'`
     * (NVD's) are folded into one `medium` tier, same normalization
     * `Bouy\PackagesService::normalizeSeverity()` already applies on the
     * reporting side; anything else unclassifiable falls to `unknown`.
     * Shared by `MonitorsController::vulnerabilitiesCellHtml()` (the
     * Software tab's per-package cell) and `DigestService` (the daily
     * digest's per-package breakdown), so the two can't drift apart.
     *
     * @param array<int, array{severity?: string|null}> $vulnerabilities
     * @return array{critical: int, high: int, medium: int, low: int, unknown: int}
     */
    public static function severityCountsFromList(array $vulnerabilities): array {
        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];

        foreach ($vulnerabilities as $vulnerability) {
            $tier = match ($vulnerability['severity'] ?? null) {
                'critical' => 'critical',
                'high' => 'high',
                'moderate', 'medium' => 'medium',
                'low' => 'low',
                default => 'unknown',
            };

            $counts[$tier]++;
        }

        return $counts;
    }

    /**
     * The full cell/card value: total + severity range, plus a
     * "Details" button opening the slideout — unless `$showDetailsButton`
     * is `false`, for a caller that already makes its *own* wrapping
     * element the slideout trigger instead (see `Monitor::
     * metricFrameHtml()`'s own `$dataAttributes`, which carries the
     * exact same `data-harbour-vulnerabilities`/`element-id`/`params`
     * trio this button would otherwise render). Returns
     * {@see noneIndicatorHtml()} when `$counts` is all zero, regardless.
     *
     * @param array{critical: int, high: int, medium: int, low: int, unknown: int} $counts
     * @param int $elementId The monitor the slideout should load.
     * @param array<string, string> $slideoutParams Extra query params merged onto the slideout request alongside `elementId` — e.g. `['ecosystem' => 'npm', 'package' => 'axios']` or `['product' => 'php']` to scope it to a single row's own vulnerabilities rather than the whole monitor's.
     * @param bool $showDetailsButton
     * @return string
     */
    public static function summaryHtml(array $counts, int $elementId, array $slideoutParams = [], bool $showDetailsButton = true): string {
        // `.harbour-vulnerabilities-cell`/`-summary`, `.harbour-platform-
        // status`, and `.harbour-none-indicator` (admin.scss) aren't
        // registered by default — safe to call on every row, Yii dedupes
        // a repeat `registerCssFile()` by path.
        Harbour::getInstance()->registerSharedCss();

        $total = array_sum($counts);

        if ($total === 0) return self::noneIndicatorHtml();

        $totalSpan = Html::tag('span', Html::encode((string) $total));
        $rangeLine = self::rangeHtml($counts);
        $summary = Html::tag('div', $totalSpan . $rangeLine, ['class' => 'harbour-vulnerabilities-summary']);

        if (!$showDetailsButton) {
            return Html::tag('div', $summary, ['class' => 'harbour-vulnerabilities-cell']);
        }

        $detailsButton = Html::tag('button', Craft::t('harbour', 'Details'), [
            'type' => 'button',
            'class' => ['btn', 'small'],
            'data' => [
                'harbour-vulnerabilities' => '1',
                'element-id' => $elementId,
                // Yii's `Html::renderTagAttributes()` JSON-encodes an
                // array value under the `data` key into one attribute —
                // `registerSlideoutJs()`'s click handler reads it back
                // with `JSON.parse()`.
                'params' => $slideoutParams,
            ],
        ]);

        return Html::tag('div', $summary . $detailsButton, ['class' => 'harbour-vulnerabilities-cell']);
    }

    /**
     * Shared "nothing to report" indicator — Craft's own `.checkbox-icon`
     * (the checkmark badge native "Enabled" indicators already use
     * elsewhere in the CP, see `ElementHelper::attributeHtml()`'s own
     * boolean-attribute rendering) paired with the word "none" instead of
     * a bare `0`. Also reused by `Monitor::unresolvedIncidentsHtml()`
     * for the "Errors" column — not vulnerability-specific despite living
     * on this class, but there's no reason for a second copy of four
     * lines of markup.
     *
     * @return string
     */
    public static function noneIndicatorHtml(): string {
        Harbour::getInstance()->registerSharedCss();

        $icon = Html::tag('span', '', [
            'class' => 'checkbox-icon',
            'title' => Craft::t('app', 'Enabled'),
            'role' => 'img',
            'aria-label' => Craft::t('app', 'Enabled'),
        ]);

        return Html::tag('div', $icon . ' ' . Html::encode(Craft::t('harbour', 'none')), ['class' => 'harbour-none-indicator']);
    }

    /**
     * The lowest and highest severity tier actually present, e.g. "low –
     * critical", or just "critical" alone when every present
     * vulnerability ranks the same. Blank when there's nothing to show —
     * no vulnerabilities at all, or every one of them fell in the
     * unclassifiable `unknown` tier (not blank in that specific case:
     * reports as its own line instead, so an admin never reads "no
     * severity info" as "no vulnerabilities").
     *
     * @param array{critical: int, high: int, medium: int, low: int, unknown: int} $counts
     * @return string
     */
    public static function rangeHtml(array $counts): string {
        $present = array_values(array_filter(self::SEVERITY_RANK, static fn(string $tier): bool => $counts[$tier] > 0));

        if (empty($present)) {
            if ($counts['unknown'] === 0) return '';

            return Html::tag('div', Html::encode(Craft::t('harbour', 'unknown severity')), ['class' => ['harbour-platform-status', 'harbour-vulnerabilities-range']]);
        }

        $lowest = $present[0];
        $highest = end($present);

        $content = $lowest === $highest
            ? self::severityLabelHtml($lowest)
            : self::severityLabelHtml($lowest) . ' – ' . self::severityLabelHtml($highest);

        return Html::tag('div', $content, ['class' => ['harbour-platform-status', 'harbour-vulnerabilities-range']]);
    }

    /**
     * One word, colored by tier — blue/yellow/orange/red for low/medium/
     * high/critical respectively (`.harbour-platform-status`, the
     * wrapping line's own class, already handles the uppercase/size/base
     * color; this only overrides color on the word itself, same split
     * `Monitor::platformDurationHtml()` already uses for the Platform
     * column's own colored duration text).
     *
     * @param string $tier One of `SEVERITY_RANK`'s values.
     * @return string
     */
    private static function severityLabelHtml(string $tier): string {
        [$label, $color] = match ($tier) {
            'critical' => [Craft::t('harbour', 'critical'), 'red'],
            'high' => [Craft::t('harbour', 'high'), 'orange'],
            'medium' => [Craft::t('harbour', 'medium'), 'yellow'],
            default => [Craft::t('harbour', 'low'), 'blue'],
        };

        return Html::tag('span', Html::encode($label), ['class' => "harbour-severity--{$color}"]);
    }

    /**
     * Binds a single delegated click listener (once per page, same
     * `window.*Bound` guard `Monitor::registerTestConnectionJs()` already
     * uses) that opens a "Vulnerabilities" summary's detail list in a
     * `Craft.CpScreenSlideout` — Craft's own general-purpose slideout
     * base, not tied to any element. Call this wherever
     * {@see summaryHtml()}'s output might render — both the element
     * index (`Monitor::vulnerabilitiesHtml()`) and the Software tab's
     * per-row summaries need it, so it's bound once here rather than
     * once per call site.
     *
     * The same listener also handles a second, nested interaction: one
     * row inside that list slideout (`_vulnerabilities.twig`) being
     * clicked to show its own full description/fix/score in a second
     * `Craft.Slideout` stacked on top — `Craft.Slideout` already tracks
     * open panels and staggers them (`Craft.Slideout.openPanels`/
     * `updateStyles()`), so no extra stacking logic is needed here. Reads
     * straight back off that row's own `data-vulnerability` JSON rather
     * than a second server round trip, since `actionVulnerabilities()`
     * already sent every field the detail view needs the first time.
     *
     * @return void
     */
    public static function registerSlideoutJs(): void {
        Craft::$app->getView()->registerJs(<<<JS
        (() => {
            if (window.harbourVulnerabilitiesSlideoutBound) return;
            window.harbourVulnerabilitiesSlideoutBound = true;

            document.addEventListener('click', (event) => {
                const detailTrigger = event.target.closest('[data-harbour-vulnerability-detail]');

                if (detailTrigger) {
                    event.preventDefault();

                    let item = {};
                    try {
                        item = JSON.parse(detailTrigger.dataset.vulnerability || '{}');
                    } catch {
                        // Malformed is unreachable in practice (we control
                        // what writes this attribute) — nothing sensible
                        // to show, so just don't open anything.
                        return;
                    }

                    const body = document.createElement('div');
                    body.className = 'so-body harbour-vulnerabilities-detail';

                    const header = document.createElement('div');
                    header.className = 'harbour-vulnerabilities-item-header';

                    const source = document.createElement('span');
                    source.className = 'harbour-vulnerabilities-source';
                    source.textContent = item.source || '';
                    header.appendChild(source);

                    // `severityHtml` is our own server-rendered pill
                    // (`vulnerabilitySeverityBadgeHtml()`), not
                    // user-supplied — safe to drop in as markup, same
                    // trust level `summaryHtml()`'s own `|raw` usage
                    // already relies on. Everything else below comes from
                    // an external feed (OSV/NVD) and goes through
                    // `textContent`/property assignment instead, never
                    // `innerHTML`.
                    if (item.severityHtml) {
                        const severity = document.createElement('span');
                        severity.innerHTML = item.severityHtml;
                        header.appendChild(severity);
                    }

                    body.appendChild(header);

                    const idLine = document.createElement('div');
                    idLine.className = 'harbour-vulnerabilities-id';

                    const link = document.createElement('a');
                    link.href = item.url || '#';
                    link.target = '_blank';
                    link.rel = 'noopener';
                    link.textContent = item.id || '';
                    idLine.appendChild(link);
                    body.appendChild(idLine);

                    if (item.description) {
                        const description = document.createElement('p');
                        description.className = 'harbour-vulnerabilities-description';
                        description.textContent = item.description;
                        body.appendChild(description);
                    }

                    if (item.extra) {
                        const extra = document.createElement('p');
                        extra.className = 'harbour-vulnerabilities-extra';
                        extra.textContent = item.extra;
                        body.appendChild(extra);
                    }

                    new Craft.Slideout(body);

                    return;
                }

                const trigger = event.target.closest('[data-harbour-vulnerabilities]');
                if (!trigger) return;

                event.preventDefault();

                let params = {};
                try {
                    params = JSON.parse(trigger.dataset.params || '{}');
                } catch {
                    // Malformed is unreachable in practice (we control
                    // what writes this attribute) — falls back to an
                    // unscoped, whole-monitor slideout rather than
                    // throwing.
                }

                new Craft.CpScreenSlideout('harbour/monitors/vulnerabilities', {
                    params: Object.assign({elementId: trigger.dataset.elementId}, params),
                });
            });
        })();
        JS, key: 'harbour-vulnerabilities-slideout');
    }
}
