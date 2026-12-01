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

namespace digitalastronaut\craftharbour\controllers;

use Craft;
use craft\enums\Color;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\assets\highlight\HighlightAsset;
use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorIncidentsField;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorResponseTimeChartsField;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorSoftwareField;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorUptimeField;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\DateRange;
use digitalastronaut\craftharbour\helpers\IncidentResolutionStatus;
use digitalastronaut\craftharbour\helpers\PackageUpdates;
use digitalastronaut\craftharbour\helpers\PlatformSupport;
use digitalastronaut\craftharbour\helpers\PlatformVersionTracking;
use digitalastronaut\craftharbour\helpers\RelativeTime;
use digitalastronaut\craftharbour\helpers\Vulnerabilities;

use Carbon\Carbon;
use yii\web\NotFoundHttpException;

/**
 * Class MonitorsController
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorsController extends Controller {
    public $defaultAction = 'index';
    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    /**
     * Twig's tags, prints, and comments, unclosed ones running to the end
     * — ported as-is from `resources/js/common/utils/highlight-languages.ts`
     * in craftcms/cms#20245, the PR that adds native Twig highlighting to
     * `Craft.highlighter`. See `twigDecorations()`.
     */
    private const TWIG_REGION_PATTERN = '/\{#[\s\S]*?(?:#\}|$)|\{\{[\s\S]*?(?:\}\}|$)|\{%[\s\S]*?(?:%\}|$)/';

    /**
     * `[className, regex, captureGroup]` triples, tried in order — an
     * earlier pattern's match wins over a later one's, same precedence
     * `craftcms/cms#20245`'s own `matchRanges()` uses. Ported from that
     * PR's `twigPatterns`, with one change: PCRE can't compile a
     * variable-length lookbehind (`preg_match_all(): ... lookbehind
     * assertion is not limited`), unlike the JS regex engine, so the
     * keyword-after-`{%` and function-after-`|` patterns match a wider
     * `[prefix][name]` span and class only the captured `name` (group 1)
     * — the same `group` option Craft's own compiled `php` tokenizer
     * already uses for its `class Foo`/`new Foo`-style type names.
     */
    private const TWIG_PATTERNS = [
        ['string', '/"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'/', 0],
        ['keyword', '/^\{%[-~]?\s*([A-Za-z_]\w*)/', 1],
        ['tag', '/^\{[{%][-~]?|[-~]?[}%]\}$/', 0],
        ['function', '/\|\s*([A-Za-z_]\w*)/', 1],
        ['function', '/\b[A-Za-z_]\w*(?=\s*\()/', 0],
        ['property', '/(?<=\.)[A-Za-z_]\w*/', 0],
        ['literal', '/\b(?:true|false|null|none)\b/i', 0],
        ['keyword', '/\b(?:and|as|b-and|b-or|b-xor|else|ends with|if|in|is|matches|not|only|or|starts with|with|xor)\b/', 0],
        ['number', '/\b\d+(?:\.\d+)?\b/', 0],
    ];

    /**
     * Percentiles marked on the response-time distribution chart, keyed
     * by the suffix used in `buildLatencyDistribution()`'s return keys
     * (`p50Ms`, `p50BinIndex`, etc).
     *
     * @var array<string, float>
     */
    private const RESPONSE_TIME_PERCENTILES = ['p50' => 0.50, 'p90' => 0.90, 'p99' => 0.99];

    /**
     * `Bouy\ResponseTimeService::resolutionFor()` picks one bucket
     * resolution for an entire query from how old *its start* is —
     * daily only once that start is older than Bouy's own
     * `HOURLY_RETENTION_DAYS` (14) — regardless of how short the
     * requested span is. The calendar heatmap needs daily buckets no
     * matter which picker range is selected, so
     * `actionResponseTimeHeatmap()` always queries from at least this
     * far back (+1 day of safety margin) even when the picker's own
     * selection is more recent, then filters the response back down to
     * the selected days before returning them.
     */
    private const HEATMAP_MIN_LOOKBACK_DAYS = 15;

    /**
     * Character cap on the message preview `incidentTitleCellHtml()`
     * shows under the exception class in the incidents table — long
     * enough to actually be useful, short enough that even a verbose
     * message can't grow the row.
     */
    private const MESSAGE_PREVIEW_LENGTH = 100;

    /**
     * @return Response
     */
    public function actionIndex(): Response {
        $this->requirePermission('harbour:manage-monitors');

        return $this->renderTemplate('harbour/pages/_monitors.twig');
    }

    /**
     * Shows one incident's full detail — including its stack trace and
     * code preview, which the "Error monitoring" tab's
     * `Craft.VueAdminTable` only links through to rather than rendering
     * inline.
     *
     * @param int $elementId
     * @param string $fingerprint
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionIncident(int $elementId, string $fingerprint): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $incident = null;

        foreach ($monitor->getLastIncidents() ?? [] as $candidate) {
            if (($candidate['fingerprint'] ?? null) === $fingerprint) {
                $incident = $candidate;
                break;
            }
        }

        if ($incident === null) throw new NotFoundHttpException('Incident not found.');

        // This page's own events chart (`data-occurrence-chart`) is drawn
        // by the same `admin.js` the Uptime/Incidents/Performance tiles
        // use, so it needs that bundle registered too.
        Harbour::getInstance()->registerAdminAssets();

        // Same `Craft.highlighter` (TanStack Highlight) the Project Config
        // utility uses for its YAML diff — see that template's `{% js %}`
        // block for the pattern this one follows.
        Craft::$app->getView()->registerAssetBundle(HighlightAsset::class);

        return $this->renderTemplate('harbour/pages/_incident.twig', [
            'monitor' => $monitor,
            'incident' => $incident,
            'firstSeen' => $this->relativeIncidentTime($incident['firstOccurredAt'] ?? null),
            'lastSeen' => $this->relativeIncidentTime($incident['lastOccurredAt'] ?? null),
            'urlPath' => $this->urlPath($incident['url'] ?? null),
            'codePreview' => isset($incident['codePreview']) ? $this->viewCodePreview($incident['codePreview']) : null,
            'stackTrace' => !empty($incident['stackTrace']) ? $this->viewStackTrace($incident['stackTrace']) : null,
            'recentOccurrences' => $this->viewRecentOccurrences($incident['recentOccurrences'] ?? []),
            'occurrenceTrend' => $incident['occurrenceTrend'] ?? [],
            'activityLabel' => $this->incidentStatusLabel($incident['status'] ?? null)[0] ?? null,
            'resolutionStatus' => $incident['resolutionStatus'] ?? IncidentResolutionStatus::UNRESOLVED,
            'resolutionStatusOptions' => IncidentResolutionStatus::options(),
        ]);
    }

    /**
     * The Dashboard tab's "Software" tile — same markup
     * `MonitorSoftwareField::formHtml()` used to render inline as a tab,
     * now its own page. Needs the full `registerAdminAssets()` bundle
     * (not just `registerSharedCss()`) now that this field also renders
     * the "Maintenance" echarts scatter chart.
     *
     * The Maintenance chart's date-range picker is rendered separately
     * from `formHtml()` and handed to the template as `actionButton` —
     * see `MonitorSoftwareField::maintenanceRangePickerHtml()`'s own
     * docblock for why it lives in the page header instead of inline in
     * the field body.
     *
     * @param int $elementId
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionSoftware(int $elementId): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        Harbour::getInstance()->registerAdminAssets();

        // The Platform table's two rows and each package table's own
        // rows all render a "Details" button via `Vulnerabilities::
        // summaryHtml()` once their own ajax fetch resolves (`platform.js`/
        // `actionPlatform()`, `actionPackages()`) — but that JSON response
        // itself can't register a `<script>` tag, so the click-delegation
        // listener those buttons need has to be bound here, on the page
        // load that actually contains them.
        Vulnerabilities::registerSlideoutJs();

        $softwareField = new MonitorSoftwareField();

        return $this->renderTemplate('harbour/pages/_monitor-software.twig', [
            'monitor' => $monitor,
            'fieldHtml' => $softwareField->formHtml($monitor),
            'actionButton' => $softwareField->maintenanceRangePickerHtml($monitor),
        ]);
    }

    /**
     * The Dashboard tab's "Uptime" tile — same markup `MonitorUptimeField::
     * formHtml()` used to render inline as a tab, now its own page.
     *
     * @param int $elementId
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionUptime(int $elementId): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        Harbour::getInstance()->registerAdminAssets();

        return $this->renderTemplate('harbour/pages/_monitor-uptime.twig', [
            'monitor' => $monitor,
            'fieldHtml' => (new MonitorUptimeField())->formHtml($monitor),
        ]);
    }

    /**
     * The Dashboard tab's "Error monitoring" tile — same markup
     * `MonitorIncidentsField::formHtml()` used to render inline as a tab,
     * now its own page.
     *
     * @param int $elementId
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionIncidents(int $elementId): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        Harbour::getInstance()->registerAdminAssets();

        return $this->renderTemplate('harbour/pages/_monitor-incidents.twig', [
            'monitor' => $monitor,
            'fieldHtml' => (new MonitorIncidentsField())->formHtml($monitor),
        ]);
    }

    /**
     * The Dashboard tab's "Performance" tile — same markup
     * `MonitorResponseTimeChartsField::formHtml()` used to render inline as
     * a tab, now its own page.
     *
     * @param int $elementId
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionPerformance(int $elementId): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        Harbour::getInstance()->registerAdminAssets();

        return $this->renderTemplate('harbour/pages/_monitor-performance.twig', [
            'monitor' => $monitor,
            'fieldHtml' => (new MonitorResponseTimeChartsField())->formHtml($monitor),
        ]);
    }

    /**
     * Formats Bouy's `recentOccurrences` ring buffer (see `IncidentsService::
     * RECENT_OCCURRENCES_LIMIT` on the Bouy side) for the incident detail
     * page's "Recent requests" table — already newest-first by the time it
     * gets here.
     *
     * @param array<int, array{occurredAt: string, userAgent: string|null}> $recentOccurrences
     * @return array<int, array{occurredAt: string, userAgent: string|null}>
     */
    private function viewRecentOccurrences(array $recentOccurrences): array {
        return array_map(fn(array $occurrence): array => [
            'occurredAt' => $this->relativeIncidentTime($occurrence['occurredAt'] ?? null),
            'userAgent' => $occurrence['userAgent'] ?? null,
        ], $recentOccurrences);
    }

    /**
     * Flattens `SourcePreviewService::buildPreview()`'s per-line array into
     * what the template hands `Craft.highlighter.highlight()`: the whole
     * snippet as one string (so multi-line tokens like comments highlight
     * correctly, unlike highlighting each line in isolation would), plus
     * the bits needed to make its output line up with the real file —
     * `startLine` to relabel the gutter (the highlighter always numbers
     * from 1) and an error-line `decorations` entry so that row gets
     * marked, the same way Project Config marks diff `+`/`-` lines.
     *
     * @param array{label: string, lines: array<int, array{line: int, code: string, isErrorLine: bool}>} $codePreview
     * @return array{label: string, code: string, lang: string, startLine: int, decorations: array}
     */
    private function viewCodePreview(array $codePreview): array {
        $lines = $codePreview['lines'] ?? [];
        $label = $codePreview['label'] ?? '';
        $code = implode("\n", array_column($lines, 'code'));
        $errorLine = null;

        foreach ($lines as $index => $line) {
            if ($line['isErrorLine'] ?? false) {
                $errorLine = $index + 1;
                break;
            }
        }

        $decorations = $errorLine !== null ? [['lines' => $errorLine, 'className' => 'is-error-line']] : [];
        $isTwig = str_ends_with($label, '.twig');

        if ($isTwig) {
            $decorations = [...$decorations, ...$this->twigDecorations($code)];
        }

        return [
            'label' => $label,
            'code' => $code,
            // `Craft.highlighter` doesn't ship a Twig grammar in this
            // Craft version — that only lands in 6.x (craftcms/cms#20245)
            // — so `html` is the closest native fit for a `.twig` file:
            // it tokenizes any real markup correctly and otherwise leaves
            // `{{ }}`/`{% %}` alone. `twigDecorations()` below layers
            // Twig's own tag/keyword/string/etc. coloring on top of
            // that — `Craft.highlighter` nests `range` decorations inside
            // whatever base token they fall within (see `viewStackTrace()`'s
            // docblock), so this still works even where that's a single
            // HTML `string` token, e.g. `href="{{ url }}"`. Delete this
            // temporary stand-in (and `TWIG_REGION_PATTERN`/`TWIG_PATTERNS`/
            // `twigDecorations()`/`matchTwigRanges()`) once upgrading to a
            // Craft version with native Twig support — swap back to
            // `lang: 'twig'` and drop the decorations this computes.
            'lang' => str_ends_with($label, '.php') ? 'php' : 'html',
            'startLine' => $lines[0]['line'] ?? 1,
            'decorations' => $decorations,
        ];
    }

    /**
     * `range` decorations for Twig's tags, prints, and comments within
     * `$code` — ported from `resources/js/common/utils/highlight-languages.ts`
     * in craftcms/cms#20245 (the PR that adds native Twig highlighting to
     * `Craft.highlighter`, merged for 6.x) rather than written from
     * scratch, since that's already a vetted implementation. Unlike that
     * PR's version, this doesn't need to separately tokenize the
     * surrounding markup as HTML and splice around Twig's regions —
     * `Craft.highlighter`'s own decoration nesting does that splicing for
     * free once these decorations are handed to it alongside `lang: 'html'`.
     *
     * @param string $code
     * @return array<int, array{range: array{0: int, 1: int}, className: string}>
     */
    private function twigDecorations(string $code): array {
        $decorations = [];

        if (!preg_match_all(self::TWIG_REGION_PATTERN, $code, $matches, PREG_OFFSET_CAPTURE)) {
            return $decorations;
        }

        foreach ($matches[0] as [$region, $start]) {
            if (str_starts_with($region, '{#')) {
                $decorations[] = ['range' => [$start, $start + strlen($region)], 'className' => 'comment'];
                continue;
            }

            foreach ($this->matchTwigRanges($region) as $range) {
                $decorations[] = [
                    'range' => [$range['start'] + $start, $range['end'] + $start],
                    'className' => $range['className'],
                ];
            }
        }

        return $decorations;
    }

    /**
     * Ranges for `TWIG_PATTERNS`' matches in `$code` (one `{{ }}`/`{% %}`
     * region at a time, see `twigDecorations()`) — an earlier pattern's
     * match wins over a later, overlapping one, same precedence the
     * ported `matchRanges()` in craftcms/cms#20245 uses.
     *
     * @param string $code
     * @return array<int, array{className: string, start: int, end: int}>
     */
    private function matchTwigRanges(string $code): array {
        $taken = [];
        $ranges = [];

        foreach (self::TWIG_PATTERNS as [$className, $regex, $group]) {
            if (!preg_match_all($regex, $code, $matches, PREG_OFFSET_CAPTURE)) continue;

            foreach ($matches[$group] as [$match, $start]) {
                $end = $start + strlen($match);

                if ($start === $end) continue;

                $overlapsTaken = false;

                for ($i = $start; $i < $end; $i++) {
                    if ($taken[$i] ?? false) {
                        $overlapsTaken = true;
                        break;
                    }
                }

                if ($overlapsTaken) continue;

                for ($i = $start; $i < $end; $i++) $taken[$i] = true;

                $ranges[] = ['className' => $className, 'start' => $start, 'end' => $end];
            }
        }

        return $ranges;
    }

    /**
     * Every frame in a trace repeats the same shape — `#N <file>(<line>):
     * <callable>()` — and across frames it's overwhelmingly file paths
     * (largely Yii/Craft-core `vendor/` noise) with the actual call
     * varying underneath. This splits each frame into `range` decorations
     * so `Craft.highlighter` can style the pieces separately: the file's
     * basename (its directory is exactly the repeating noise this is
     * trying to de-emphasize), the line number (not its surrounding
     * parens), the class/namespace before `->`/`::`, and the method/
     * function name — with the frame's `#N `/directory/parens/colon left
     * in the dim `is-frame-location` color that wraps the whole thing.
     * E.g. for `#6 .../Template.php(461): Twig\Template->compileSource()`,
     * `Template.php` is the file, `461` the line, `Twig\Template` the
     * class, `compileSource` the method.
     *
     * `Craft.highlighter` nests overlapping `range` decorations in array
     * order — first = innermost, so its color wins over an enclosing
     * one — which is why file/line are pushed before the `is-frame-location`
     * decoration that encloses them.
     *
     * @param string $stackTrace
     * @return array{code: string, decorations: array<int, array{range: array{0: int, 1: int}, className: string}>}
     */
    private function viewStackTrace(string $stackTrace): array {
        $decorations = [];

        if (preg_match_all(
            '/^(#\d+\s+(.+?)(?:\((\d+)\))?):\s*(?:([\w\\\\]+)(?:->|::))?(\w+)\(/m',
            $stackTrace,
            $matches,
            PREG_OFFSET_CAPTURE
        )) {
            foreach ($matches[1] as $i => [$location, $locationOffset]) {
                [$file, $fileOffset] = $matches[2][$i];
                [$lineNumber, $lineNumberOffset] = $matches[3][$i];

                // Only a real `<file>(<line>)` frame has a line number —
                // `[internal function]` frames don't, and aren't a file
                // path worth calling out either.
                if ($lineNumberOffset !== -1) {
                    // Only the basename — the directory part of the path
                    // is exactly the kind of repeating noise the enclosing
                    // `is-frame-location` is already there to dim.
                    $basename = basename($file);
                    $basenameOffset = $fileOffset + strlen($file) - strlen($basename);

                    $decorations[] = [
                        'range' => [$basenameOffset, $basenameOffset + strlen($basename)],
                        'className' => 'is-frame-file',
                    ];
                    $decorations[] = [
                        'range' => [$lineNumberOffset, $lineNumberOffset + strlen($lineNumber)],
                        'className' => 'is-frame-line',
                    ];
                }

                [$class, $classOffset] = $matches[4][$i];
                if ($classOffset !== -1) {
                    $decorations[] = [
                        'range' => [$classOffset, $classOffset + strlen($class)],
                        'className' => 'is-frame-class',
                    ];
                }

                [$method, $methodOffset] = $matches[5][$i];
                $decorations[] = [
                    'range' => [$methodOffset, $methodOffset + strlen($method)],
                    'className' => 'is-frame-method',
                ];

                // `range` is a `[start, end]` tuple, not a `{start, end}`
                // object — confirmed by running the actual highlighter
                // bundle, since that distinction isn't documented anywhere.
                // Pushed last so it wraps (rather than overrides) the
                // file/line decorations nested inside its range.
                $decorations[] = [
                    'range' => [$locationOffset, $locationOffset + strlen($location)],
                    'className' => 'is-frame-location',
                ];
            }
        }

        return [
            'code' => $stackTrace,
            'decorations' => $decorations,
        ];
    }

    /**
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionTestConnection(): Response {
        $this->requirePermission('harbour:manage-monitors');
        $this->requirePostRequest();

        $monitor = Monitor::find()->id((int) $this->request->getRequiredBodyParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $result = Harbour::getInstance()->getPolling()->poll($monitor);

        // Set as a session flash (shown by `notifications.twig` on
        // whichever page reads it next) rather than left for the JS
        // caller to show from the response body directly — the client
        // reloads the page right after this request to pick up the
        // fresh status chip/"Last checked" text either way, and that
        // reload was racing its own display of the response message:
        // the browser was tearing the page down before a notice handed
        // to it in the ajax response ever got a chance to paint. A flash
        // set here instead survives into the reloaded page's own render
        // and needs no such timing dance.
        if ($result['status'] === Monitor::STATUS_HEALTHY) {
            Craft::$app->getSession()->setSuccess(Craft::t('harbour', 'Connected.'));
        } else {
            Craft::$app->getSession()->setError(Craft::t('harbour', 'Couldn’t connect: {error}', [
                'error' => $result['error'] ?? Craft::t('harbour', 'unknown error'),
            ]));
        }

        return $this->asSuccess(data: $result);
    }

    /**
     * Sets an incident's resolution status from the incident detail
     * page's status dropdown — POSTs to Bouy (`PollingService::
     * setIncidentStatus()`), since Bouy is the source of truth for every
     * incident reaching this action now that connectivity outages are
     * reported to their own table instead of merged in here.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionSetIncidentStatus(): Response {
        $this->requirePermission('harbour:manage-monitors');
        $this->requirePostRequest();

        $monitor = Monitor::find()->id((int) $this->request->getRequiredBodyParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $fingerprint = (string) $this->request->getRequiredBodyParam('fingerprint');
        $resolutionStatus = (string) $this->request->getRequiredBodyParam('resolutionStatus');

        if (!in_array($resolutionStatus, IncidentResolutionStatus::handles(), true)) {
            return $this->asFailure(Craft::t('harbour', 'Unknown resolution status.'));
        }

        if (!Harbour::getInstance()->getPolling()->setIncidentStatus($monitor, $fingerprint, $resolutionStatus)) {
            return $this->asFailure(Craft::t('harbour', "Couldn’t reach this monitor to update the incident."));
        }

        return $this->asSuccess(Craft::t('harbour', 'Incident marked {status}.', [
            'status' => mb_strtolower(IncidentResolutionStatus::label($resolutionStatus)),
        ]));
    }

    /**
     * `tableDataEndpoint` for the "Error monitoring" tab's
     * `Craft.VueAdminTable` — paging and searching through
     * `Monitor::$lastIncidents` now happens here against the in-memory
     * array, since the admin table's **data mode** (the field's previous
     * approach, see `MonitorIncidentsField`) doesn't support pagination.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionIncidentsTableData(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $incidents = $monitor->getLastIncidents() ?? [];

        // Scopes the table to the same `dateRange`/`startDate`/`endDate`
        // the heatmap/stat tiles above it already read — `admin.js`'s
        // `initIncidentsField()` sends these as part of every request
        // this endpoint gets (via its `onQueryParams` callback), so the
        // table never shows a row for an incident that didn't actually
        // occur within whatever the picker currently has selected.
        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDateParam = $this->request->getQueryParam('startDate');
        $endDateParam = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDateParam, $endDateParam);
        $selectedStartDate = $selectedStart->toDateString();
        $selectedEndDate = $selectedEnd->copy()->subSecond()->toDateString();

        $incidents = array_values(array_filter(
            $incidents,
            fn(array $incident): bool => $this->incidentHasOccurrenceInRange($incident, $selectedStartDate, $selectedEndDate),
        ));

        $search = trim((string) $this->request->getQueryParam('search', ''));

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $incidents = array_values(array_filter($incidents, fn(array $incident): bool =>
                str_contains(mb_strtolower($incident['exceptionClass'] ?? ''), $needle)
                || str_contains(mb_strtolower($incident['message'] ?? ''), $needle)
                || str_contains(mb_strtolower((string) ($incident['statusCode'] ?? '')), $needle)
            ));
        }

        // The "Events", "Age", "Resolved in", and "Last seen" columns
        // sort on the raw occurrence count / timestamps (or, for
        // "Resolved in", a value derived from them — see
        // `timeToResolutionSeconds()`), not the formatted strings
        // `incidentTableRow()` turns them into (see `relativeIncidentTime()`/
        // `timeToResolutionLabel()`) — so this has to happen here, against
        // `$incidents`, before those get mapped to row shape below.
        // Callable sort keys, same pattern `actionPackages()` already
        // uses for its own three sortable columns. With no `sort` param,
        // `$incidents` keeps whatever order `getLastIncidents()` already
        // returned it in.
        $sortField = $this->request->getQueryParam('sort.0.field');
        $sortDir = $this->request->getQueryParam('sort.0.direction') === 'asc' ? 1 : -1;

        if ($sortField === 'resolvedIn') {
            // A plain `?? PHP_INT_MAX` sentinel would flip unresolved
            // incidents (the common case) to the *front* under a
            // descending sort, instead of staying last the way "no
            // meaningful value yet" should read regardless of direction
            // — so this compares explicitly instead of going through the
            // shared `$sortDir * (...)` shape below.
            usort($incidents, function(array $a, array $b) use ($sortDir): int {
                $secondsA = $this->timeToResolutionSeconds($a);
                $secondsB = $this->timeToResolutionSeconds($b);

                if ($secondsA === null && $secondsB === null) return 0;
                if ($secondsA === null) return 1;
                if ($secondsB === null) return -1;

                return $sortDir * ($secondsA <=> $secondsB);
            });
        } else {
            $sortKey = match ($sortField) {
                'firstSeen' => fn(array $i): string => $i['firstOccurredAt'] ?? '',
                'lastSeen' => fn(array $i): string => $i['lastOccurredAt'] ?? '',
                'occurrenceCount' => fn(array $i): int => $i['occurrenceCount'] ?? 0,
                'resolutionStatus' => fn(array $i): string => $i['resolutionStatus'] ?? IncidentResolutionStatus::UNRESOLVED,
                default => null,
            };

            if ($sortKey !== null) {
                usort($incidents, fn(array $a, array $b): int => $sortDir * ($sortKey($a) <=> $sortKey($b)));
            }
        }

        $total = count($incidents);
        $perPage = (int) $this->request->getQueryParam('per_page', 10) ?: 10;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max((int) $this->request->getQueryParam('page', 1), 1), $lastPage);

        $pageOfIncidents = array_slice($incidents, ($page - 1) * $perPage, $perPage);

        return $this->asJson([
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $lastPage,
                'next_page_url' => null,
                'prev_page_url' => null,
                'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to' => min($page * $perPage, $total),
            ],
            'data' => array_map(fn(array $incident): array => $this->incidentTableRow($monitor, $incident), $pageOfIncidents),
        ]);
    }

    /**
     * Backs the "Error monitoring" tab's incidents heatmap and its period
     * picker (same `DateRange::handles()` wiring as
     * `actionResponseTimeHeatmap()`) — one cell per day across the picked
     * range, colored by that day's total occurrence count across *every*
     * incident, not just one fingerprint. `Monitor::$lastIncidents` has no
     * table-wide time aggregation of its own (`actionIncidentsTableData()`
     * just paginates the flat array), but each incident already carries
     * its own `occurrenceTrend` (see `actionIncident()`) — a zero-filled
     * `{date, count}[]` computed per fingerprint on the Bouy side — so
     * summing those across incidents gets a cross-incident daily total
     * without a second live call to Bouy or re-deriving anything from
     * `firstOccurredAt`/`lastOccurredAt`. Every day in the picked range
     * gets a row even when no incident has any data for it at all — a
     * genuinely quiet range is exactly what should render as a full grid
     * of "No incidents" cells, not an empty chart.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionIncidentsHeatmap(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDate, $endDate);

        $countsByDate = [];
        $exceptionsByDate = [];

        foreach ($monitor->getLastIncidents() ?? [] as $incident) {
            $exceptionClass = $incident['exceptionClass'] ?? '';

            foreach ($incident['occurrenceTrend'] ?? [] as $point) {
                $date = $point['date'] ?? null;
                $count = (int) ($point['count'] ?? 0);

                if ($date === null || $count === 0) continue;

                $countsByDate[$date] = ($countsByDate[$date] ?? 0) + $count;
                $exceptionsByDate[$date][$exceptionClass] = ($exceptionsByDate[$date][$exceptionClass] ?? 0) + $count;
            }
        }

        // `$selectedEnd` is an exclusive upper bound (either the next
        // day's midnight, or the current moment) — same convention
        // `actionResponseTimeHeatmap()` uses — so stepping back a second
        // before reading its date lands on the correct last *inclusive*
        // calendar day in both cases.
        $cursor = $selectedStart->copy()->startOfDay();
        $lastDate = $selectedEnd->copy()->subSecond()->toDateString();

        $days = [];
        while ($cursor->toDateString() <= $lastDate) {
            $date = $cursor->toDateString();

            $days[] = [
                'date' => $date,
                'count' => $countsByDate[$date] ?? 0,
                'topExceptions' => $this->topExceptionsForDate($exceptionsByDate[$date] ?? []),
            ];

            $cursor->addDay();
        }

        $totalIncidents = $this->countDistinctIncidentsInRange(
            $monitor->getLastIncidents() ?? [],
            $selectedStart->toDateString(),
            $lastDate,
        );

        return $this->asJson([
            'days' => $days,
            'maxCount' => $countsByDate === [] ? 0 : max($countsByDate),
            'selectedStart' => $selectedStart->toDateString(),
            'selectedEnd' => $lastDate,
            'totalIncidents' => $totalIncidents,
        ]);
    }

    /**
     * Backs the "Uptime" tab's (`MonitorUptimeField`) four stat tiles
     * and its outage list — a separate endpoint from
     * `actionIncidentsHeatmap()`/`actionUptimeHeatmap()` on purpose: this
     * one needs its own round trip to Bouy's `bouy_downtime`
     * (`Harbour::getInstance()->getDowntime()`), not `Monitor::$lastIncidents`.
     *
     * `episodes` carries the *unclamped* `startedAt`/`endedAt` for every
     * outage overlapping the range, for the outage list to render real
     * durations from — `durationSeconds` on each entry is deliberately
     * clamped to the picked range instead (needed for the stat tiles'
     * sums to be correct), so the list computes its own display duration
     * from the raw timestamps rather than reusing that field.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionDowntimeStats(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDate, $endDate);

        $downtime = Harbour::getInstance()->getDowntime();
        $episodes = $downtime->getEpisodes($monitor, $selectedStart, $selectedEnd);

        if ($episodes === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for downtime data.'));
        }

        $episodesInRange = $downtime->episodesInRange($episodes, $selectedStart, $selectedEnd);
        $durationsSeconds = array_column($episodesInRange, 'durationSeconds');
        $totalOutages = \count($episodesInRange);
        $totalDowntimeSeconds = array_sum($durationsSeconds);

        return $this->asJson([
            'uptimePercent' => $downtime->uptimePercent($episodes, $selectedStart, $selectedEnd),
            'totalOutages' => $totalOutages,
            // Shown bracketed onto the "Total outages" tile itself
            // (`admin.js`'s `updateUptimeStatTiles()`) rather than as a
            // fifth tile — redundant with `average * total`, but worth
            // surfacing directly rather than making a reader do that
            // multiplication themselves.
            'totalDowntimeMinutes' => $totalOutages > 0 ? $totalDowntimeSeconds / 60 : null,
            'averageOutageDurationMinutes' => $totalOutages > 0 ? $totalDowntimeSeconds / $totalOutages / 60 : null,
            'longestOutageDurationMinutes' => $durationsSeconds !== [] ? max($durationsSeconds) / 60 : null,
            'episodes' => $episodesInRange,
        ]);
    }

    /**
     * Backs the "Uptime" tab's calendar heatmap — one cell per day,
     * colored by that day's uptime % (`admin.js`'s `uptimeHeatmapColor()`/
     * `updateUptimeHeatmapChart()`), same `HEATMAP_MIN_LOOKBACK_DAYS`
     * widening as `actionResponseTimeHeatmap()` so a short picked range
     * still renders a full calendar grid. Unlike that heatmap (or the
     * incidents one), every day here always has a real value — a quiet
     * day is `100`, not "no data" — so there's no muted "unknown" color
     * to reserve.
     *
     * Fetches the episode list once for the whole (possibly widened)
     * range, then sums each individual day's overlap against that same
     * in-memory list (`DowntimeService::uptimePercent()`) — cheap even
     * for a year-long grid, since real outages are rare enough that the
     * list itself stays small.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionUptimeHeatmap(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDate, $endDate);

        $minLookback = Carbon::now('UTC')->subDays(self::HEATMAP_MIN_LOOKBACK_DAYS)->startOfDay();
        $fetchStart = $selectedStart->lt($minLookback) ? $selectedStart : $minLookback;

        $downtime = Harbour::getInstance()->getDowntime();
        $episodes = $downtime->getEpisodes($monitor, $fetchStart, $selectedEnd);

        if ($episodes === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for downtime data.'));
        }

        // Same exclusive-upper-bound convention as `actionResponseTimeHeatmap()`.
        $selectedStartDate = $selectedStart->toDateString();
        $selectedEndDate = $selectedEnd->copy()->subSecond()->toDateString();

        $cursor = $selectedStart->copy()->startOfDay();
        $days = [];

        while ($cursor->toDateString() <= $selectedEndDate) {
            $dayStart = $cursor->copy();
            $dayEnd = $cursor->copy()->addDay();

            $days[] = [
                'date' => $cursor->toDateString(),
                'uptimePercent' => $downtime->uptimePercent($episodes, $dayStart, $dayEnd),
            ];

            $cursor->addDay();
        }

        return $this->asJson([
            'days' => $days,
            'selectedStart' => $selectedStartDate,
            'selectedEnd' => $selectedEndDate,
        ]);
    }

    /**
     * Counts distinct Bouy-reported incidents that had at least one
     * occurrence inside `[$startDate, $endDate]` (both inclusive `Y-m-d`
     * strings) — one incident counts once here regardless of how many
     * times it occurred in that window, the same "distinct bug" unit
     * Bouy's own incidents list already uses, not a sum of occurrences
     * the way `$countsByDate` (the heatmap's own tally) is.
     *
     * @param array $incidents
     * @param string $startDate
     * @param string $endDate
     * @return int
     */
    private function countDistinctIncidentsInRange(array $incidents, string $startDate, string $endDate): int {
        $count = 0;

        foreach ($incidents as $incident) {
            if ($this->incidentHasOccurrenceInRange($incident, $startDate, $endDate)) $count++;
        }

        return $count;
    }

    /**
     * Whether `$incident` has at least one occurrence inside
     * `[$startDate, $endDate]` (both inclusive `Y-m-d` strings) — the
     * per-incident predicate `countDistinctIncidentsInRange()` counts
     * with, and `actionIncidentsTableData()` filters the incidents table
     * itself down to, so the table only ever lists rows that actually
     * belong to whatever the date-range picker above it has selected.
     *
     * @param array{occurrenceTrend?: array<int, array{date?: string, count?: int}>} $incident
     * @param string $startDate
     * @param string $endDate
     * @return bool
     */
    private function incidentHasOccurrenceInRange(array $incident, string $startDate, string $endDate): bool {
        foreach ($incident['occurrenceTrend'] ?? [] as $point) {
            $date = $point['date'] ?? null;
            $count = (int) ($point['count'] ?? 0);

            if ($count > 0 && $date !== null && $date >= $startDate && $date <= $endDate) return true;
        }

        return false;
    }

    /**
     * Top 3 exception classes (by summed occurrence count) behind one
     * day's heatmap total, newest-count-first — surfaced in that cell's
     * tooltip so hovering still answers "which bug caused this" without a
     * second chart.
     *
     * @param array<string, int> $countsByException
     * @return array<int, array{exceptionClass: string, count: int}>
     */
    private function topExceptionsForDate(array $countsByException): array {
        arsort($countsByException);

        $top = [];
        foreach (array_slice($countsByException, 0, 3, true) as $exceptionClass => $count) {
            $top[] = ['exceptionClass' => $exceptionClass, 'count' => $count];
        }

        return $top;
    }

    /**
     * Backs the "Performance" tab's period picker (`DateRange::handles()`,
     * ported from Craft's own `Craft.ui.createDateRangePicker()` wiring —
     * see `_dateRangeField.twig`). Harbour holds no response-time history
     * of its own: every call resolves the picked range and asks
     * `ResponseTimeService::getSeries()` for it, which is itself a
     * short-TTL cache in front of a live call to Bouy — never a local
     * table.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionResponseTimeSeries(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        // An incompatible Bouy's range endpoints can't be trusted any more
        // than its status report can (see `PollingService::
        // pollIncompatible()`) — refused before ever calling out, same
        // "couldn't reach" failure shape the chart already knows how to
        // show, rather than a live fetch against a shape this Harbour
        // doesn't understand.
        if ($monitor->lastStatus === Monitor::STATUS_INCOMPATIBLE) {
            return $this->asFailure(Craft::t('harbour', 'This monitor’s Bouy version isn’t compatible with this Harbour — charts are disabled until one side is updated.'));
        }

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$start, $end] = DateRange::resolve($dateRange, $startDate, $endDate);

        $series = Harbour::getInstance()->getResponseTime()->getSeries($monitor, $start, $end);

        if ($series === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for response-time data.'));
        }

        // A second, independent fetch of the `cacheHit` leg (see Bouy's
        // `ResponseTimeService::LEG_BIN_EDGES_MS`) — its own short-TTL
        // cache, same as `$series`'s. Best-effort: a cache-hit tile
        // showing "—" isn't worth failing the whole response time chart
        // over, so a `null` fetch here just leaves `cacheHitPercent` null
        // rather than propagating as a failure.
        $cacheHitSeries = Harbour::getInstance()->getResponseTime()->getSeries($monitor, $start, $end, 'cacheHit', 'rum');
        $cacheHitPercent = $cacheHitSeries !== null ? $this->cacheHitPercentFromBuckets($cacheHitSeries['buckets'] ?? []) : null;

        return $this->asJson([
            'points' => $series['buckets'] ?? [],
            'resolutionMinutes' => $series['resolutionMinutes'] ?? null,
            'distribution' => $this->buildLatencyDistribution($series['buckets'] ?? [], $series['binEdgesMs'] ?? []),
            // Lets the time-series chart anchor its x-axis to the picked
            // range itself rather than wherever the data happens to
            // start/end, so generated ticks land on consistent boundaries.
            'selectedStart' => $start->toIso8601String(),
            'selectedEnd' => $end->toIso8601String(),
            'cacheHitPercent' => $cacheHitPercent,
            'components' => $this->buildComponentSeries($monitor, $start, $end),
        ]);
    }

    /**
     * Navigation Timing API phases, in the order a request actually
     * moves through them — the "Request components" chart stacks them
     * in this order so the band reads top-to-bottom as a waterfall.
     * Each is its own `leg` on Bouy's side (see Bouy's
     * `ResponseTimeService::LEG_BIN_EDGES_MS`); `fullLoad`/`appServer`/
     * `cacheHit` are deliberately excluded since they aren't phases of
     * one request but whole-page-view or synthetic/cache numbers.
     */
    private const RESPONSE_TIME_COMPONENT_LEGS = ['dns', 'tcp', 'tls', 'ttfb', 'download', 'domProcessing'];

    /**
     * One more independent fetch per component leg, same shape as the
     * `cacheHit` fetch above — best-effort per leg, so a single leg
     * Bouy can't answer just drops out of every bucket's breakdown
     * rather than failing the whole chart. Buckets from every leg are
     * zero-filled to the same windows (see Bouy's `ResponseTimeService::
     * windowsBetween()`), so they line up by `bucketStart` without
     * needing to be matched up here.
     *
     * @param Monitor $monitor
     * @param Carbon $start
     * @param Carbon $end
     * @return array{points: array<int, array<string, mixed>>, resolutionMinutes: int|null}|null `null` if no leg returned any data.
     */
    private function buildComponentSeries(Monitor $monitor, Carbon $start, Carbon $end): ?array {
        $byBucket = [];
        $resolutionMinutes = null;

        foreach (self::RESPONSE_TIME_COMPONENT_LEGS as $leg) {
            $legSeries = Harbour::getInstance()->getResponseTime()->getSeries($monitor, $start, $end, $leg, 'rum');

            if ($legSeries === null) continue;

            $resolutionMinutes ??= $legSeries['resolutionMinutes'] ?? null;

            foreach ($legSeries['buckets'] ?? [] as $bucket) {
                $bucketStart = $bucket['bucketStart'] ?? null;

                if ($bucketStart === null) continue;

                $byBucket[$bucketStart][$leg] = $bucket['avgMs'] ?? 0;
            }
        }

        if ($byBucket === []) return null;

        ksort($byBucket);

        $points = [];
        foreach ($byBucket as $bucketStart => $legs) {
            $points[] = array_merge(['bucketStart' => $bucketStart], $legs);
        }

        return ['points' => $points, 'resolutionMinutes' => $resolutionMinutes];
    }

    /**
     * Cache-hit percentage from the `cacheHit` leg's exact histogram bin
     * counts — deliberately *not* a weighted average of each bucket's
     * `avgMs` the way a real ms-duration leg would be averaged. Bouy's
     * `ResponseTimeService::getReportForRange()` rounds `avgMs` to an
     * `int` (correct for a real duration, meaningless sub-millisecond
     * precision otherwise), but `cacheHit`'s `avgMs` is really an
     * average of 0/1 values standing in for a ratio (see that leg's own
     * docblock on Bouy's `ResponseTimeService::LEG_BIN_EDGES_MS`) — a
     * bucket with 2 hits and 1 miss has a true ratio of 0.667, which
     * rounds to `1` and would read as "100% hit rate". `bin0Count`
     * (misses, value `<1`) and `bin1Count` (hits, value `1-2`) are exact
     * integer counts with no such rounding, so summing those directly
     * across every bucket gives the real ratio instead.
     *
     * @param array<int, array{histogram: int[]}> $buckets
     * @return float|null `null` if there's no cache-hit data at all.
     */
    private function cacheHitPercentFromBuckets(array $buckets): ?float {
        $hits = 0;
        $total = 0;

        foreach ($buckets as $bucket) {
            $histogram = $bucket['histogram'] ?? [];
            $hits += (int) ($histogram[1] ?? 0);
            $total += (int) ($histogram[0] ?? 0) + (int) ($histogram[1] ?? 0);
        }

        return $total > 0 ? round($hits / $total * 100, 1) : null;
    }

    /**
     * Backs the "Performance" tab's "Request volume" chart. Harbour
     * holds no request-count history of its own, same reasoning as
     * `actionResponseTimeSeries()`: every call resolves the picked range
     * and asks `RequestVolumeService::getSeries()` for it, itself a
     * short-TTL cache in front of a live call to Bouy.
     *
     * Also folds in an *estimated* total-including-cache series —
     * `originRpm / (1 - cacheHitPercent)` per point, using the same
     * `cacheHit` leg `actionResponseTimeSeries()` reads — rather than
     * exposing only what PHP itself saw. Bouy's origin count is
     * deliberately scoped to document requests only (see Bouy's
     * `PluginTrait::isDocumentResponse()`), the same population the RUM
     * `cacheHit` ratio is measured over, so the two combine without
     * mixing in asset/API traffic the ratio was never measured against.
     * A bucket with no `cacheHit` samples yet (or a ratio of exactly
     * 100%, which would divide by zero) just carries `estimatedRpm: null`
     * rather than a fabricated number.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionRequestVolumeSeries(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        // Same incompatible-version refusal as `actionResponseTimeSeries()` —
        // see that action's own comment.
        if ($monitor->lastStatus === Monitor::STATUS_INCOMPATIBLE) {
            return $this->asFailure(Craft::t('harbour', 'This monitor’s Bouy version isn’t compatible with this Harbour — charts are disabled until one side is updated.'));
        }

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$start, $end] = DateRange::resolve($dateRange, $startDate, $endDate);

        $series = Harbour::getInstance()->getRequestVolume()->getSeries($monitor, $start, $end);

        if ($series === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for request-volume data.'));
        }

        $cacheHitSeries = Harbour::getInstance()->getResponseTime()->getSeries($monitor, $start, $end, 'cacheHit', 'rum');

        return $this->asJson([
            'points' => $this->withEstimatedRpm($series['buckets'] ?? [], $cacheHitSeries['buckets'] ?? []),
            'resolutionMinutes' => $series['resolutionMinutes'] ?? null,
            'selectedStart' => $start->toIso8601String(),
            'selectedEnd' => $end->toIso8601String(),
        ]);
    }

    /**
     * Pairs each request-volume point with the `cacheHit` bucket landing
     * in the exact same window (matched by `bucketStart`, same join key
     * `buildComponentSeries()` uses for its own per-leg buckets) and adds
     * `estimatedRpm` — `null` wherever that window has no cache-hit
     * samples or a 100% hit ratio, rather than a divide-by-zero or a
     * number with nothing backing it.
     *
     * @param array<int, array{bucketStart: string, requestCount: int, requestsPerMinute: float}> $requestBuckets
     * @param array<int, array{bucketStart: string, histogram: int[]}> $cacheHitBuckets
     * @return array<int, array<string, mixed>>
     */
    private function withEstimatedRpm(array $requestBuckets, array $cacheHitBuckets): array {
        $cacheHitPercentByBucket = [];
        foreach ($cacheHitBuckets as $bucket) {
            $histogram = $bucket['histogram'] ?? [];
            $hits = (int) ($histogram[1] ?? 0);
            $total = $hits + (int) ($histogram[0] ?? 0);

            if ($total > 0) $cacheHitPercentByBucket[$bucket['bucketStart']] = $hits / $total;
        }

        return array_map(function(array $point) use ($cacheHitPercentByBucket): array {
            $cacheHitRatio = $cacheHitPercentByBucket[$point['bucketStart']] ?? null;

            $point['estimatedRpm'] = $cacheHitRatio !== null && $cacheHitRatio < 1
                ? round($point['requestsPerMinute'] / (1 - $cacheHitRatio), 2)
                : null;

            return $point;
        }, $requestBuckets);
    }

    /**
     * Backs the "Performance" tab's calendar heatmap — now shows exactly
     * the picker's own selected range (one calendar-year "row" per year
     * it touches, stacked by `admin.js`), rather than always the
     * trailing year with the selection merely highlighted inside it.
     * What's queried from Bouy can still reach further back than what's
     * selected (see `HEATMAP_MIN_LOOKBACK_DAYS`), but only the selected
     * days are returned.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionResponseTimeHeatmap(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDate, $endDate);

        $minLookback = Carbon::now('UTC')->subDays(self::HEATMAP_MIN_LOOKBACK_DAYS)->startOfDay();
        $fetchStart = $selectedStart->lt($minLookback) ? $selectedStart : $minLookback;

        $series = Harbour::getInstance()->getResponseTime()->getSeries($monitor, $fetchStart, $selectedEnd);

        if ($series === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for response-time data.'));
        }

        // `$selectedEnd` is an exclusive upper bound (either the next
        // day's midnight, or the current moment) — stepping back a
        // second before reading its date lands on the correct last
        // *inclusive* calendar day in both cases.
        $selectedStartDate = $selectedStart->toDateString();
        $selectedEndDate = $selectedEnd->copy()->subSecond()->toDateString();

        $days = array_values(array_filter(array_map(static fn(array $point): array => [
            'date' => substr((string) $point['bucketStart'], 0, 10),
            'avgMs' => $point['avgMs'],
            'sampleCount' => $point['sampleCount'],
        ], $series['buckets'] ?? []), static fn(array $day): bool => $day['date'] >= $selectedStartDate && $day['date'] <= $selectedEndDate));

        return $this->asJson([
            'days' => $days,
            'selectedStart' => $selectedStartDate,
            'selectedEnd' => $selectedEndDate,
        ]);
    }

    /**
     * `tableDataEndpoint` for the Software tab's two per-ecosystem
     * `Craft.VueAdminTable`s (Composer, npm — see `MonitorSoftwareField::
     * registerAdminTableJs()`), scoped by the required `ecosystem` param to
     * whichever one asked. Harbour holds no package data of its own: every
     * call asks `PackagesService::getReport()` for Bouy's last cached audit
     * result, through its own hour-long cache rather than a live call per
     * visit. Transitive packages are filtered out entirely here — they
     * never reach either table, only contribute to their direct parent's
     * `transitiveDependencyCount` (computed on Bouy's side, see that
     * plugin's own `PackagesService::buildRequireGraph()`). With no
     * explicit sort (the table's initial load), vulnerable/critical
     * packages come first, then outdated ones, then everything else
     * alphabetically — so whatever's most actionable is already at the
     * top. Clicking the "Status", "Vulnerabilities", or "Sub-dependencies"
     * column header (the table's three `sortField` columns — see
     * `MonitorSoftwareField`) re-sorts by that instead, just toggling
     * which end it starts from.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionPackages(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $ecosystem = (string) $this->request->getRequiredQueryParam('ecosystem');

        $report = Harbour::getInstance()->getPackages()->getReport($monitor);

        if ($report === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for dependency data.'));
        }

        $packages = array_values(array_filter(
            $report['packages'] ?? [],
            static fn(array $p): bool => $p['ecosystem'] === $ecosystem && !empty($p['direct'])
        ));

        $search = trim((string) $this->request->getQueryParam('search', ''));

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $packages = array_values(array_filter($packages, fn(array $p): bool => str_contains(mb_strtolower($p['name']), $needle)));
        }

        $sortField = $this->request->getQueryParam('sort.0.field');

        // 'status'/'vulnerabilities'/'transitiveDependencies' are the
        // table's three `sortField: true` columns (see
        // `MonitorSoftwareField::registerAdminTableJs()`) — anything else
        // (no explicit sort, or an unrecognized field) falls back to the
        // same urgency-first default `packageSortRank()` already gives
        // the unsorted table.
        $sortKey = match ($sortField) {
            'status' => fn(array $p): int => $this->packageSortRank($p),
            'vulnerabilities' => fn(array $p): int => count($p['vulnerabilities'] ?? []),
            'transitiveDependencies' => fn(array $p): int => $p['transitiveDependencyCount'] ?? 0,
            default => fn(array $p): int => $this->packageSortRank($p),
        };

        $sortDir = $this->request->getQueryParam('sort.0.direction') === 'desc' ? -1 : 1;

        usort($packages, fn(array $a, array $b): int =>
            $sortDir * ($sortKey($a) <=> $sortKey($b)) ?: strcasecmp($a['name'], $b['name']));

        $total = count($packages);
        $perPage = (int) $this->request->getQueryParam('per_page', 10) ?: 10;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max((int) $this->request->getQueryParam('page', 1), 1), $lastPage);

        $pageOfPackages = array_slice($packages, ($page - 1) * $perPage, $perPage);

        return $this->asJson([
            'pagination' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => $lastPage,
                'next_page_url' => null,
                'prev_page_url' => null,
                'from' => $total === 0 ? 0 : ($page - 1) * $perPage + 1,
                'to' => min($page * $perPage, $total),
            ],
            'data' => array_map(fn(array $p): array => $this->packageTableRow($p, $monitor), $pageOfPackages),
        ]);
    }

    /**
     * Backs the Software tab's "Platform" table — PHP and whichever
     * database engine this monitor's site actually runs, each with its
     * end-of-life status and known-vulnerability count already computed
     * on Bouy's side (`PlatformService::refresh()`, Bouy). `updateHtml`
     * reuses the exact same `packageUpdateKind()`/`packageUpdateKindLabel()`
     * classification the Composer/npm tables' own `packageStatusBadgeHtml()`
     * already applies, just compared against `latestVersion` (Bouy's own
     * `PlatformService::endOfLifeInfo()` — the newest version across
     * *every* release line, not only the installed one's own, so a
     * newer major/minor line always surfaces here rather than only ever
     * showing a same-line patch bump). `supportHtml` is the same "support
     * phrase + colored duration" line the element index's own "Platform"
     * column shows underneath its label/version — see `Harbour\helpers\
     * PlatformSupport::statusLineHtml()` — just that one line, since the
     * label/version are already this table's own "Component"/"Installed"
     * columns. All three are precomputed server-side rather than built
     * as one-off badges in `admin.js` — see that file's
     * `initPlatformField()` for where they land.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionPlatform(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $report = Harbour::getInstance()->getPlatform()->getReport($monitor);

        if ($report === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for platform data.'));
        }

        $components = array_map(fn(array $component): array => [
            'label' => $component['label'],
            'installedVersion' => $component['installedVersion'],
            'latestVersion' => $component['latestVersion'],
            'updateHtml' => $this->platformUpdateHtml(
                $component['installedVersion'],
                $this->platformComparisonLatestVersion($component),
                $this->platformIsCritical($component),
            ),
            'supportHtml' => PlatformSupport::statusLineHtml($component),
            // Same total+range+"Details" (or checkmark "none") the
            // element index's own "Vulnerabilities" column shows — see
            // `Vulnerabilities::summaryHtml()`. Scoped to this one
            // component via `product`, so its "Details" button opens
            // just this component's own vulnerabilities, not every
            // other component's (or every package's) too.
            'vulnerabilitiesHtml' => Vulnerabilities::summaryHtml(
                $this->platformSeverityCounts($component['vulnerabilities'] ?? []),
                $monitor->id,
                ['product' => $component['product']],
            ),
        ], $report['components']);

        return $this->asJson(['components' => $components]);
    }

    /**
     * Which of a platform component's two "newer version" fields
     * `platformUpdateHtml()` should actually diff the installed version
     * against — see `PlatformVersionTracking::latestVersionToCompare()`
     * for `Settings::$phpVersionTracking`/`$mysqlVersionTracking`'s whole
     * effect, also shared by `DigestService::platformUpdates()`.
     *
     * Deliberately only changes which field `platformUpdateHtml()` diffs
     * against, not that method itself — the resulting comparison still
     * only ever surfaces a `patch`-kind badge in `PATCH` mode, since
     * `latestPatchVersion` is by construction on the installed version's
     * own cycle. `latestVersion` itself is still sent back to the
     * frontend unconditionally (`actionPlatform()`'s own `'latestVersion'`
     * key) — an admin can always see the true overall-newest version,
     * only the urgency badge respects this setting.
     *
     * A critical vulnerability against the installed version is a
     * separate signal that's never routed through here at all — see
     * `PollingService::computeNeedsAttention()`.
     *
     * @param array{product: string, latestVersion: string|null, latestPatchVersion?: string|null} $component
     * @return string|null
     */
    private function platformComparisonLatestVersion(array $component): ?string {
        return PlatformVersionTracking::latestVersionToCompare($component);
    }

    /**
     * Same shape as `packageStatusBadgeHtml()`'s outdated branch —
     * reuses that same `packageUpdateKind()`/`packageUpdateKindLabel()`
     * pair directly rather than a parallel copy, since both are just
     * "classify the jump between two version strings" on an installed/
     * latest pair, regardless of which table they came from. Also
     * mirrors that method's own "Critical" chip: PHP/database has no
     * `craftCritical`-style release tagging of its own (there's no
     * upstream feed for "this PHP point release is a security fix"),
     * so `$isCritical` here is driven purely by `platformIsCritical()`'s
     * own NVD-critical-vulnerability check — but once true, it's shown
     * and suppresses "Up to date" the exact same way, for the exact
     * same reason: a critical CVE against the installed version is
     * still critical even with nothing newer to update to yet.
     *
     * @param string $installed
     * @param string|null $latest
     * @param bool $isCritical
     * @return string
     */
    private function platformUpdateHtml(string $installed, ?string $latest, bool $isCritical): string {
        $chips = [];

        if ($isCritical) {
            $chips[] = Html::tag('span', Cp::statusLabelHtml([
                'color' => Color::Red,
                'label' => Craft::t('harbour', 'Critical'),
            ]), ['class' => 'harbour-critical-chip']);
        }

        if ($latest !== null && version_compare($latest, $installed, '>')) {
            $kind = $this->packageUpdateKind($installed, $latest);
            $label = $kind !== null
                ? Craft::t('harbour', '{kind} update', ['kind' => $this->packageUpdateKindLabel($kind)])
                : Craft::t('harbour', 'Update');

            // Same yellow/orange/red split `packageStatusBadgeHtml()`
            // already draws for the same reason — a patch-only bump is
            // lower-urgency than a minor one, and a major bump most
            // urgent of all.
            $color = match ($kind) {
                'patch' => Color::Yellow,
                'major' => Color::Red,
                default => Color::Orange,
            };

            $chips[] = Cp::statusLabelHtml(['color' => $color, 'label' => $label]);
        } elseif (!$isCritical) {
            $chips[] = Cp::statusLabelHtml(['color' => Color::Teal, 'label' => Craft::t('harbour', 'Up to date')]);
        }

        if (count($chips) === 1) return $chips[0];

        // No `registerSharedCss()` call — same reasoning
        // `packageStatusBadgeHtml()`'s own version of this wrapper
        // documents: this runs inside `actionPlatform()`'s JSON
        // response, and `actionSoftware()` already calls
        // `registerAdminAssets()` on the page that hosts this AJAX call.
        return Html::tag('div', implode('', $chips), ['class' => 'harbour-update-chips']);
    }

    /**
     * Whether `platformUpdateHtml()` should lead with its "Critical"
     * chip — any critical-severity NVD vulnerability against this
     * component's installed version, same `criticalCount` the
     * "Vulnerabilities" column's own summary already reads via
     * `platformSeverityCounts()`. Unlike `packageIsCritical()`, there's
     * no release-tagging source to also check here — PHP/MySQL/MariaDB/
     * PostgreSQL releases aren't marked critical by anything this
     * plugin's two feeds (endoflife.date, NVD) report.
     *
     * @param array{vulnerabilities?: array{criticalCount?: int}} $component
     * @return bool
     */
    private function platformIsCritical(array $component): bool {
        return ($component['vulnerabilities']['criticalCount'] ?? 0) > 0;
    }

    /**
     * Renames `$vulnerabilities`' own `criticalCount`/`highCount`/
     * `mediumCount`/`lowCount`/`unknownCount` (`Bouy\PlatformService::
     * vulnerabilitySummary()`'s own keys) onto `Vulnerabilities::
     * summaryHtml()`'s expected `critical`/`high`/`medium`/`low`/
     * `unknown` shape — same tiers, just not the same key names.
     *
     * @param array{criticalCount?: int, highCount?: int, mediumCount?: int, lowCount?: int, unknownCount?: int} $vulnerabilities
     * @return array{critical: int, high: int, medium: int, low: int, unknown: int}
     */
    private function platformSeverityCounts(array $vulnerabilities): array {
        return [
            'critical' => $vulnerabilities['criticalCount'] ?? 0,
            'high' => $vulnerabilities['highCount'] ?? 0,
            'medium' => $vulnerabilities['mediumCount'] ?? 0,
            'low' => $vulnerabilities['lowCount'] ?? 0,
            'unknown' => $vulnerabilities['unknownCount'] ?? 0,
        ];
    }

    /**
     * Backs every "Vulnerabilities" column's slideout — the element
     * index's own, and the Software tab's per-row ones (the Platform
     * table's two rows, each package table's own rows). A read-only
     * `Craft.CpScreenSlideout` (no `->action()` call below, so no save
     * button ever appears) listing known vulnerabilities, most severe
     * first — every one across this monitor's composer/npm dependencies
     * and PHP/database platform by default, or just one row's own when
     * `$ecosystem`+`$package` (a single package) or `$product` (a single
     * platform component) narrow it — see `Harbour\helpers\Vulnerabilities::
     * summaryHtml()`'s own `$slideoutParams`, which is what a per-row
     * "Details" button actually sends. Both sources are fetched live
     * (`packageVulnerabilityRows()`/`platformVulnerabilityRows()`) rather
     * than read off the condensed, polled `Monitor::$lastReport` snapshot
     * the element index's own column reads — a single on-demand call per
     * click is a different cost profile than the index's one-call-per-
     * visible-row-per-page-load that snapshot exists to avoid.
     *
     * @param int $elementId
     * @param string|null $ecosystem
     * @param string|null $package
     * @param string|null $product
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionVulnerabilities(int $elementId, ?string $ecosystem = null, ?string $package = null, ?string $product = null): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id($elementId)->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        // Each row's "Details" button only ever scopes *one* of these two
        // (`product` for a Platform row, `ecosystem`+`package` for a
        // Composer/npm one) — calling both methods unconditionally here
        // would scope the one that was asked for while still pulling in
        // every vulnerability from the *other*, unscoped source every
        // time. Only the index column's own monitor-wide button (no
        // params at all, see `Monitor::vulnerabilitiesHtml()`) actually
        // wants both.
        $items = match (true) {
            $product !== null => $this->platformVulnerabilityRows($monitor, $product),
            $ecosystem !== null && $package !== null => $this->packageVulnerabilityRows($monitor, $ecosystem, $package),
            default => [
                ...$this->packageVulnerabilityRows($monitor),
                ...$this->platformVulnerabilityRows($monitor),
            ],
        };

        usort($items, static fn(array $a, array $b): int => $a['severityRank'] <=> $b['severityRank']);

        $title = match (true) {
            $package !== null => Craft::t('harbour', 'Vulnerabilities — {package}', ['package' => $package]),
            $product !== null => Craft::t('harbour', 'Vulnerabilities — {product}', ['product' => $product]),
            default => Craft::t('harbour', 'Vulnerabilities'),
        };

        Harbour::getInstance()->registerSharedCss();

        return $this->asCpScreen()
            ->title($title)
            ->contentTemplate('harbour/components/_vulnerabilities.twig', ['items' => $items]);
    }

    /**
     * One row per composer/npm vulnerability, read live from `Harbour\
     * PackagesService::getReport()` — the same full per-package list the
     * Software tab's own Composer/npm tables already use, just flattened
     * to one entry per *vulnerability* instead of one per package.
     * Scoped to a single package when both `$ecosystem` and `$package`
     * are given (a per-row "Details" button's own slideout), otherwise
     * every package on the monitor.
     *
     * @param Monitor $monitor
     * @param string|null $ecosystem
     * @param string|null $package
     * @return array<int, array{source: string, id: string, description: string|null, severityHtml: string, severityRank: int, extra: string|null, url: string}>
     */
    private function packageVulnerabilityRows(Monitor $monitor, ?string $ecosystem = null, ?string $package = null): array {
        $report = Harbour::getInstance()->getPackages()->getReport($monitor);
        $rows = [];

        foreach ($report['packages'] ?? [] as $pkg) {
            if ($ecosystem !== null && $package !== null && ($pkg['ecosystem'] !== $ecosystem || $pkg['name'] !== $package)) continue;

            foreach ($pkg['vulnerabilities'] ?? [] as $vulnerability) {
                $severity = $vulnerability['severity'] ?? null;

                $rows[] = [
                    'source' => "{$pkg['ecosystem']} · {$pkg['name']}",
                    'id' => $vulnerability['id'],
                    'description' => $vulnerability['summary'],
                    'severityHtml' => $this->vulnerabilitySeverityBadgeHtml($severity),
                    'severityRank' => $this->vulnerabilitySeverityRank($severity),
                    'extra' => $vulnerability['fixedIn'] !== null
                        ? Craft::t('harbour', 'Fixed in {version}', ['version' => $vulnerability['fixedIn']])
                        : null,
                    'url' => $vulnerability['url'],
                ];
            }
        }

        return $rows;
    }

    /**
     * One row per PHP/database vulnerability, read live from `Harbour\
     * PlatformService::getReport()` — each component's own
     * `vulnerabilities.items` (see `Bouy\PlatformService::
     * vulnerabilitySummary()`), the most-severe-first slice NVD's full
     * CVE list was already capped and sorted down to on Bouy's side.
     * Scoped to a single component when `$product` is given (a per-row
     * "Details" button's own slideout), otherwise every component.
     *
     * @param Monitor $monitor
     * @param string|null $product One of `Bouy\PlatformService::PRODUCTS`' own keys, e.g. `'php'`/`'mysql'`.
     * @return array<int, array{source: string, id: string, description: string|null, severityHtml: string, severityRank: int, extra: string|null, url: string}>
     */
    private function platformVulnerabilityRows(Monitor $monitor, ?string $product = null): array {
        $report = Harbour::getInstance()->getPlatform()->getReport($monitor);
        $rows = [];

        foreach ($report['components'] ?? [] as $component) {
            if ($product !== null && $component['product'] !== $product) continue;

            foreach ($component['vulnerabilities']['items'] ?? [] as $item) {
                $severity = $item['severity'] ?? null;

                $rows[] = [
                    'source' => $component['label'],
                    'id' => $item['id'],
                    'description' => $item['description'],
                    'severityHtml' => $this->vulnerabilitySeverityBadgeHtml($severity),
                    'severityRank' => $this->vulnerabilitySeverityRank($severity),
                    'extra' => $item['score'] !== null ? Craft::t('harbour', 'CVSS {score}', ['score' => $item['score']]) : null,
                    'url' => $item['url'],
                ];
            }
        }

        return $rows;
    }

    /**
     * `'moderate'` (OSV's own term, composer/npm rows only) and
     * `'medium'` (NVD's, platform rows only) are treated as one tier —
     * same normalization `Bouy\PackagesService::normalizeSeverity()`
     * already applies for the element index's own severity range.
     *
     * @param string|null $severity
     * @return string
     */
    private function vulnerabilitySeverityBadgeHtml(?string $severity): string {
        [$color, $label] = match ($severity) {
            'critical' => [Color::Red, Craft::t('harbour', 'Critical')],
            'high' => [Color::Orange, Craft::t('harbour', 'High')],
            'moderate', 'medium' => [Color::Yellow, Craft::t('harbour', 'Medium')],
            'low' => [Color::Blue, Craft::t('harbour', 'Low')],
            default => [Color::Gray, Craft::t('harbour', 'Unknown')],
        };

        return Cp::statusLabelHtml(['color' => $color, 'label' => $label]);
    }

    /**
     * @param string|null $severity
     * @return int Lower sorts first — most severe at the top of the slideout's list.
     */
    private function vulnerabilitySeverityRank(?string $severity): int {
        return match ($severity) {
            'critical' => 0,
            'high' => 1,
            'moderate', 'medium' => 2,
            'low' => 3,
            default => 4,
        };
    }

    /**
     * Backs the Software tab's "Maintenance" chart. Each of Bouy's
     * events already *is* one chart point — one row per detected batch
     * of changes, with its components and weighted percentage
     * precomputed at write time (`MaintenanceEventsService::
     * recordBatch()`, Bouy-side) — so this is a thin shape-map rather
     * than an aggregator: an earlier version of this action re-grouped
     * raw per-component rows and re-derived each one's weighted percent
     * on every single read, which is exactly the repeated work moving
     * that computation to Bouy's write side was meant to avoid.
     *
     * @return Response
     * @throws NotFoundHttpException
     */
    public function actionMaintenanceEvents(): Response {
        $this->requirePermission('harbour:manage-monitors');

        $monitor = Monitor::find()->id((int) $this->request->getRequiredQueryParam('elementId'))->status(null)->one();

        if ($monitor === null) throw new NotFoundHttpException('Monitor not found.');

        $dateRange = (string) $this->request->getQueryParam('dateRange', DateRange::RANGE_PAST_90_DAYS);
        $startDate = $this->request->getQueryParam('startDate');
        $endDate = $this->request->getQueryParam('endDate');

        [$selectedStart, $selectedEnd] = DateRange::resolve($dateRange, $startDate, $endDate);

        $events = Harbour::getInstance()->getMaintenanceEvents()->getEvents($monitor, $selectedStart, $selectedEnd);

        if ($events === null) {
            return $this->asFailure(Craft::t('harbour', 'Couldn’t reach this monitor for maintenance data.'));
        }

        $points = array_map(static fn(array $event): array => [
            'date' => $event['detectedAt'],
            'category' => $event['category'],
            'count' => count($event['components']),
            'percent' => $event['percent'],
            'components' => array_map(static fn(array $c): array => [
                'name' => $c['name'],
                'oldVersion' => $c['oldVersion'],
                'newVersion' => $c['newVersion'],
            ], $event['components']),
        ], $events);

        return $this->asJson(['points' => $points]);
    }

    /**
     * 0 (critical Craft/plugin update, or any OSV vulnerability) sorts
     * before 1 (outdated) before 2 (everything else) — see
     * `actionPackages()`. A critical Craft/plugin update
     * (`craftCritical`, see Bouy's `StatusService::updatesByPackageName()`)
     * is the same *kind* of signal a critical OSV vulnerability is —
     * known-exploitable code — so it shares that top rank rather than
     * only being reflected in the badge color.
     *
     * @param array $package
     * @return int
     */
    private function packageSortRank(array $package): int {
        if (!empty($package['vulnerabilities']) || !empty($package['craftCritical'])) return 0;
        if ($this->isOutdatedDirect($package)) return 1;

        return 2;
    }

    /**
     * @param array{direct?: bool, version: string, latestVersion?: string|null} $package
     * @return bool
     */
    private function isOutdatedDirect(array $package): bool {
        return PackageUpdates::isOutdatedDirect($package);
    }

    /**
     * One `Craft.VueAdminTable` row. `title` is the special `__slot:title`
     * column (see `MonitorSoftwareField::registerAdminTableJs()`) — unlike
     * every other column here, that slot text-interpolates its value
     * rather than rendering it as HTML (confirmed the hard way: a `<span>`
     * badge put there once showed up as literal escaped markup instead of
     * a badge). No `ecosystem`/`direct` columns — the table itself is
     * already scoped to one ecosystem (`actionPackages()`'s `ecosystem`
     * param), and every row reaching this point is direct by construction
     * (transitive packages were already filtered out).
     *
     * @param array{name: string, ecosystem: string, version: string, direct: bool, latestVersion: string|null, vulnerabilities: array, transitiveDependencyCount?: int} $package
     * @param Monitor $monitor
     * @return array
     */
    private function packageTableRow(array $package, Monitor $monitor): array {
        return [
            'id' => "{$package['ecosystem']}|{$package['name']}",
            'title' => $package['name'],
            'version' => Html::encode($package['version']),
            'latestVersion' => Html::encode($package['latestVersion'] ?? ''),
            'transitiveDependencies' => (string) ($package['transitiveDependencyCount'] ?? 0),
            'vulnerabilities' => $this->vulnerabilitiesCellHtml($package, $monitor),
            'status' => $this->packageStatusBadgeHtml($package),
        ];
    }

    /**
     * `craftCritical` (sourced from Craft's own update feed, see Bouy's
     * `StatusService::updatesByPackageName()`) and a critical OSV
     * vulnerability don't get their own special-cased *replacement*
     * badge any more — the kind badge below (`{kind} update`, same
     * patch/minor/major classification every other package gets) still
     * renders as usual. Either one instead *adds* the same dark-red
     * "Critical" chip `Monitor::updatesBadgeHtml()` already shows at the
     * monitor level, right next to it — one visual language for "this
     * needs action" everywhere in this plugin, not a second one that
     * only shows up per row. "Up to date" is suppressed when critical,
     * same reasoning as that monitor-level chip: pairing it with
     * "Critical" alongside it would read as contradictory (a known
     * vulnerability with no fix released yet is still critical, even
     * though there's nothing newer to update to).
     *
     * @param array{direct?: bool, version: string, latestVersion?: string|null, vulnerabilities: array, craftCritical?: bool} $package
     * @return string
     */
    private function packageStatusBadgeHtml(array $package): string {
        $isCritical = $this->packageIsCritical($package);
        $chips = [];

        if ($isCritical) {
            $chips[] = Html::tag('span', Cp::statusLabelHtml([
                'color' => Color::Red,
                'label' => Craft::t('harbour', 'Critical'),
            ]), ['class' => 'harbour-critical-chip']);
        }

        if ($this->isOutdatedDirect($package)) {
            $kind = $this->packageUpdateKind($package['version'], $package['latestVersion']);

            $label = $kind !== null
                ? Craft::t('harbour', '{kind} update', ['kind' => $this->packageUpdateKindLabel($kind)])
                : Craft::t('harbour', 'Update');

            // A patch-only bump is lower-urgency than a minor one — gets
            // a calmer yellow instead of orange — and a major bump the
            // most urgent color of the three.
            $color = match ($kind) {
                'patch' => Color::Yellow,
                'major' => Color::Red,
                default => Color::Orange,
            };

            $chips[] = Cp::statusLabelHtml(['color' => $color, 'label' => $label]);
        } elseif (!$isCritical && !empty($package['direct'])) {
            $chips[] = Cp::statusLabelHtml(['color' => Color::Teal, 'label' => Craft::t('harbour', 'Up to date')]);
        }

        if ($chips === []) return '';
        if (count($chips) === 1) return $chips[0];

        // No `registerSharedCss()` call here, unlike `Monitor::
        // updatesBadgeHtml()`'s own version of this wrapper — this runs
        // inside `actionPackages()`'s JSON response, which can't inject
        // a `<link>` tag into any page. `actionSoftware()` already calls
        // `registerAdminAssets()` (which covers this stylesheet too) on
        // the real page load that hosts the table making this AJAX call,
        // same reasoning `Vulnerabilities::registerSlideoutJs()`'s own
        // docblock gives for binding its listener there instead of here.
        return Html::tag('div', implode('', $chips), ['class' => 'harbour-update-chips']);
    }

    /**
     * Whether `packageStatusBadgeHtml()` should lead with its "Critical"
     * chip — a critical Craft/plugin release (`craftCritical`) or any
     * critical-severity OSV vulnerability already carried on this same
     * `$package['vulnerabilities']` list the "Vulnerabilities" column
     * reads (`vulnerabilitiesCellHtml()`). Same tally
     * `Vulnerabilities::severityCountsFromList()` already gives that
     * column, read here for just the one tier that matters.
     *
     * @param array{vulnerabilities: array, craftCritical?: bool} $package
     * @return bool
     */
    private function packageIsCritical(array $package): bool {
        if (!empty($package['craftCritical'])) return true;

        return Vulnerabilities::severityCountsFromList($package['vulnerabilities'] ?? [])['critical'] > 0;
    }

    /**
     * "Vulnerabilities" column cell — same total+range+"Details" (or
     * checkmark "none") the element index's own "Vulnerabilities" column
     * shows (see `Vulnerabilities::summaryHtml()`), scoped to just this
     * one package via `ecosystem`+`package` so its "Details" button
     * opens only this package's own vulnerabilities, not every other
     * package's (or the platform's) too.
     *
     * @param array{ecosystem: string, name: string, vulnerabilities: array<int, array{severity: string|null}>} $package
     * @param Monitor $monitor
     * @return string
     */
    private function vulnerabilitiesCellHtml(array $package, Monitor $monitor): string {
        $counts = Vulnerabilities::severityCountsFromList($package['vulnerabilities'] ?? []);

        return Vulnerabilities::summaryHtml($counts, $monitor->id, ['ecosystem' => $package['ecosystem'], 'package' => $package['name']]);
    }

    /**
     * @param string $installed
     * @param string $latest
     * @return string|null
     */
    private function packageUpdateKind(string $installed, string $latest): ?string {
        return PackageUpdates::kind($installed, $latest);
    }

    /**
     * @param string $kind One of `packageUpdateKind()`'s return values.
     * @return string
     */
    private function packageUpdateKindLabel(string $kind): string {
        return match ($kind) {
            'major' => Craft::t('harbour', 'Major'),
            'minor' => Craft::t('harbour', 'Minor'),
            default => Craft::t('harbour', 'Patch'),
        };
    }

    /**
     * @param Monitor $monitor
     * @param array{fingerprint: string, exceptionClass: string, message: string, statusCode: int, occurrenceCount: int, firstOccurredAt: string, lastOccurredAt: string, resolvedAt?: string|null, resolutionStatus?: string, status?: string} $incident
     * @return array
     */
    private function incidentTableRow(Monitor $monitor, array $incident): array {
        $url = UrlHelper::cpUrl("harbour/monitors/{$monitor->id}/incidents/{$incident['fingerprint']}");

        return [
            'id' => $incident['fingerprint'] ?? '',
            'title' => $this->incidentTitleCellHtml($incident, $url),
            'trend' => $this->occurrenceTrendHtml($incident['occurrenceTrend'] ?? [], $incident['status'] ?? null),
            'resolutionStatus' => $this->incidentResolutionStatusHtml($incident),
            'occurrenceCount' => (string) ($incident['occurrenceCount'] ?? 1),
            'firstSeen' => $this->relativeIncidentTime($incident['firstOccurredAt'] ?? null),
            'resolvedIn' => $this->timeToResolutionLabel($incident),
            'lastSeen' => $this->relativeIncidentTime($incident['lastOccurredAt'] ?? null),
        ];
    }

    /**
     * Chip for the "Error monitoring" table's "Status" column — same
     * `Cp::statusLabelHtml()` idiom every other status cell in this
     * controller already uses (package/platform status, etc.), just
     * colored/labeled from `IncidentResolutionStatus` instead.
     *
     * @param array{resolutionStatus?: string} $incident
     * @return string
     */
    private function incidentResolutionStatusHtml(array $incident): string {
        $status = $incident['resolutionStatus'] ?? IncidentResolutionStatus::UNRESOLVED;

        return Cp::statusLabelHtml([
            'color' => IncidentResolutionStatus::color($status),
            'label' => IncidentResolutionStatus::label($status),
        ]);
    }

    /**
     * Markup for the "Exception" column's cell: the exception class
     * (e.g. `Twig\Error\SyntaxError`) as a link through to the incident
     * detail page — same identifier that page's own title/breadcrumb
     * use, so a row here and that page agree on what to call the
     * incident — with the incident's own `message` underneath it,
     * truncated to `MESSAGE_PREVIEW_LENGTH` characters so an especially
     * long message still can't grow the row unbounded. The full message
     * survives as the line's `title` attribute, so hovering still
     * reveals it without opening the detail page; `.harbour-incident-message`
     * (admin.scss) wraps it at a fixed 250px/12px rather than truncating
     * to one line, so the character cap alone decides how tall this
     * gets, not the column's own width.
     *
     * Built as a raw HTML string rather than through `__slot:title`
     * (`Craft.VueAdminTable`'s own special column for exactly a title +
     * link, see the admin-table asset's README) — that slot has no
     * concept of a second line underneath it. Relies instead on
     * `Craft.VueAdminTable` setting every regular column's value
     * directly as the cell's `innerHTML`, the same mechanism the `trend`
     * column's own `occurrenceTrendHtml()` already uses.
     *
     * @param array{exceptionClass?: string, message?: string} $incident
     * @param string $url
     * @return string
     */
    private function incidentTitleCellHtml(array $incident, string $url): string {
        $exceptionClass = $incident['exceptionClass'] ?? '';
        $message = $incident['message'] ?? '';

        $titleHtml = Html::tag('a', Html::encode($exceptionClass), ['href' => $url]);

        if ($message === '') return $titleHtml;

        $truncated = mb_strlen($message) > self::MESSAGE_PREVIEW_LENGTH
            ? mb_substr($message, 0, self::MESSAGE_PREVIEW_LENGTH) . '…'
            : $message;

        $messageHtml = Html::tag('div', Html::encode($truncated), [
            'class' => 'harbour-incident-message light',
            'title' => $message,
        ]);

        return $titleHtml . $messageHtml;
    }

    /**
     * Label + CSS modifier for an incident's computed activity status —
     * matching Bouy's `IncidentsService::STATUS_*` string values,
     * duplicated here as raw strings rather than a shared dependency:
     * Harbour and Bouy only ever talk over HTTP (see `PollingService`),
     * never share PHP code.
     *
     * @param string|null $status
     * @return array{0: string, 1: string}|null
     */
    private function incidentStatusLabel(?string $status): ?array {
        if ($status === null) return null;

        return match ($status) {
            'new' => [Craft::t('harbour', 'New'), 'new'],
            'escalating' => [Craft::t('harbour', 'Escalating'), 'escalating'],
            'quiet' => [Craft::t('harbour', 'Quiet'), 'quiet'],
            'declining' => [Craft::t('harbour', 'Declining'), 'declining'],
            default => [Craft::t('harbour', 'Ongoing'), 'ongoing'],
        };
    }

    /**
     * Markup for the incidents table's "Trend" column — a mini version of
     * the incident detail page's own occurrence chart (see `admin.js`'s
     * `renderOccurrenceMiniChart()`), rendered straight into the cell:
     * `Craft.VueAdminTable` sets every field's value as the cell's
     * `innerHTML` rather than escaping it (same mechanism core's own row
     * callbacks, e.g. `entry-types/index.twig`'s "No usages" fallback,
     * rely on to inject markup), so no `callback` column is needed just
     * to get a raw chart container into the row. The computed activity
     * status (see `IncidentsService::statusFor()` on the Bouy side) is
     * shown as plain text below the chart, alongside how many days of
     * data the chart is plotting — a column of its own felt redundant
     * with the chart sitting right next to it.
     *
     * @param array<int, array{date: string, count: int}> $occurrenceTrend
     * @param string|null $status
     * @return string
     */
    private function occurrenceTrendHtml(array $occurrenceTrend, ?string $status): string {
        if (empty($occurrenceTrend)) return '';

        $chart = Html::tag('div', '', [
            'class' => 'harbour-occurrence-mini-chart',
            'data-occurrence-mini-chart' => true,
            'data-dates' => Json::encode(array_column($occurrenceTrend, 'date')),
            'data-counts' => Json::encode(array_column($occurrenceTrend, 'count')),
            'style' => 'height:56px;',
            'role' => 'img',
            'aria-label' => Craft::t('harbour', 'Daily event count'),
        ]);

        $days = Craft::t('harbour', '{days} days', ['days' => \count($occurrenceTrend)]);
        $statusLabel = $this->incidentStatusLabel($status);
        $meta = $statusLabel !== null ? "{$statusLabel[0]} · {$days}" : $days;

        return $chart . Html::tag('div', $meta, ['class' => 'light harbour-occurrence-mini-chart-meta']);
    }

    /**
     * @param string|null $value
     * @return string
     */
    private function relativeIncidentTime(?string $value): string {
        return RelativeTime::ago($value);
    }

    /**
     * Seconds between `firstOccurredAt` and `resolvedAt` — time to
     * resolution (MTTR), for the "Resolved in" column. `null` whenever
     * `resolvedAt` is `null` — true for both an Unresolved and an
     * Ignored incident (`resolvedAt` only ever holds a value while
     * `resolutionStatus` is Resolved, see `IncidentsService::
     * setResolutionStatus()` on the Bouy side), and gets cleared back
     * to `null` again the moment a Resolved bug reoccurs
     * (`recordOccurrence()`'s auto-reopen) — so this is deliberately
     * *not* filled in with some other timestamp as a fallback; a blank
     * "Resolved in" for anything that was never actually fixed is the
     * honest answer, not missing data to work around.
     *
     * @param array{firstOccurredAt?: string, resolvedAt?: string|null} $incident
     * @return int|null
     */
    private function timeToResolutionSeconds(array $incident): ?int {
        $resolvedAt = $incident['resolvedAt'] ?? null;

        if ($resolvedAt === null) return null;

        $first = DateTimeHelper::toDateTime($incident['firstOccurredAt'] ?? null);
        $resolved = DateTimeHelper::toDateTime($resolvedAt);

        if ($first === false || $resolved === false) return null;

        return max(0, $resolved->getTimestamp() - $first->getTimestamp());
    }

    /**
     * Compact span label for the "Resolved in" column, e.g. `23d`/`3mo` —
     * same unit thresholds and short-unit spelling `relativeIncidentTime()`
     * uses, just without the "ago" suffix, since this isn't relative to
     * now. Empty for an incident that isn't currently resolved (see
     * `timeToResolutionSeconds()`).
     *
     * @param array $incident
     * @return string
     */
    private function timeToResolutionLabel(array $incident): string {
        $seconds = $this->timeToResolutionSeconds($incident);

        if ($seconds === null) return '';

        [$amount, $unit] = match (true) {
            $seconds < 60 => [$seconds, 's'],
            $seconds < 3600 => [(int) floor($seconds / 60), 'min'],
            $seconds < 86400 => [(int) floor($seconds / 3600), 'h'],
            $seconds < 2592000 => [(int) floor($seconds / 86400), 'd'],
            $seconds < 31536000 => [(int) floor($seconds / 2592000), 'mo'],
            default => [(int) floor($seconds / 31536000), 'y'],
        };

        return Craft::t('harbour', '{amount}{unit}', ['amount' => $amount, 'unit' => $unit]);
    }

    /**
     * Strips the scheme and host from `$url`, leaving just the path (plus
     * query/fragment, if any) — the incident detail sidebar shows this
     * rather than the full URL since the monitor it belongs to already
     * identifies the domain.
     *
     * @param string|null $url
     * @return string|null
     */
    private function urlPath(?string $url): ?string {
        if ($url === null || $url === '') return null;

        $parts = parse_url($url);

        if ($parts === false) return $url;

        $path = ($parts['path'] ?? '') ?: '/';

        if (isset($parts['query'])) $path .= '?' . $parts['query'];
        if (isset($parts['fragment'])) $path .= '#' . $parts['fragment'];

        return $path;
    }

    /**
     * Sums every bucket's histogram into one combined distribution across
     * the whole queried range, then walks it bin-by-bin to build a
     * per-bin "% of requests in this range" distribution and estimate
     * each of `RESPONSE_TIME_PERCENTILES` via linear interpolation within
     * whichever bin it falls in — ported from
     * `MonitorResponseTimeChartsField::buildLatencyDistribution()`,
     * operating on Bouy's plain JSON buckets (and whatever `binEdgesMs`
     * that response carried) instead of local `ActiveRecord` rows, since
     * Harbour no longer stores any.
     *
     * @param array<int, array{minMs?: int, maxMs?: int, histogram?: int[]}> $buckets
     * @param int[] $binEdgesMs
     * @return array{labels: string[], percentages: float[], binStartMs: int[], p50Ms: int, p50BinIndex: int, p90Ms: int, p90BinIndex: int, p99Ms: int, p99BinIndex: int}
     */
    private function buildLatencyDistribution(array $buckets, array $binEdgesMs): array {
        $binCount = \count($binEdgesMs) + 1;
        $binCounts = array_fill(0, $binCount, 0);
        $maxObservedMs = 0;

        foreach ($buckets as $bucket) {
            $histogram = $bucket['histogram'] ?? [];

            for ($i = 0; $i < $binCount; $i++) {
                $binCounts[$i] += (int) ($histogram[$i] ?? 0);
            }

            $maxObservedMs = max($maxObservedMs, (int) ($bucket['maxMs'] ?? 0));
        }

        $total = array_sum($binCounts);

        $percentiles = [];
        foreach (self::RESPONSE_TIME_PERCENTILES as $key => $fraction) {
            $percentiles[$key] = ['targetCount' => $total * $fraction, 'ms' => 0, 'binIndex' => $binCount - 1, 'found' => false];
        }

        $labels = [];
        $percentages = [];
        $binStartMs = [];
        $cumCount = 0;

        foreach ($binCounts as $i => $count) {
            $lower = $i === 0 ? 0 : $binEdgesMs[$i - 1];
            $upper = $i < \count($binEdgesMs) ? $binEdgesMs[$i] : null;

            $labels[] = $this->responseTimeBinLabel($lower, $upper);
            $percentages[] = $total > 0 ? round($count / $total * 100, 1) : 0.0;
            $binStartMs[] = $lower;

            $prevCumCount = $cumCount;
            $cumCount += $count;

            foreach ($percentiles as &$percentile) {
                if ($percentile['found'] || $total <= 0 || $cumCount < $percentile['targetCount']) continue;

                $percentile['found'] = true;
                $percentile['binIndex'] = $i;

                if ($upper !== null && $count > 0) {
                    $fraction = ($percentile['targetCount'] - $prevCumCount) / $count;
                    $percentile['ms'] = (int) round($lower + $fraction * ($upper - $lower));
                } elseif ($upper !== null) {
                    $percentile['ms'] = $upper;
                } else {
                    $percentile['ms'] = $maxObservedMs;
                }
            }
            unset($percentile);
        }

        $result = ['labels' => $labels, 'percentages' => $percentages, 'binStartMs' => $binStartMs];
        foreach ($percentiles as $key => $percentile) {
            $result["{$key}Ms"] = $percentile['ms'];
            $result["{$key}BinIndex"] = $percentile['binIndex'];
        }

        return $result;
    }

    /**
     * @param int $lower
     * @param int|null $upper
     * @return string
     */
    private function responseTimeBinLabel(int $lower, ?int $upper): string {
        if ($upper === null) return "{$lower}ms+";

        return $lower === 0 ? "<{$upper}ms" : "{$lower}-" . ($upper - 1) . "ms";
    }
}
