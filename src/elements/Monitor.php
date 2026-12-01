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

namespace digitalastronaut\craftharbour\elements;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\enums\Color;
use craft\fieldlayoutelements\TitleField;
use craft\helpers\Cp;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;

use yii\web\Response;

use digitalastronaut\craftharbour\elements\db\MonitorQuery;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorDashboardField;
use digitalastronaut\craftharbour\fieldlayoutelements\MonitorFieldsField;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\IncidentResolutionStatus;
use digitalastronaut\craftharbour\helpers\PackageUpdates;
use digitalastronaut\craftharbour\helpers\PlatformSupport;
use digitalastronaut\craftharbour\helpers\PlatformVersionTracking;
use digitalastronaut\craftharbour\helpers\Table;
use digitalastronaut\craftharbour\helpers\Vulnerabilities;

use DateTime;

/**
 * Class Monitor
 *
 * One monitored Craft site: its Bouy base URL, API key, and the latest
 * polled status report. See `PollingService` for how `lastStatus`/
 * `lastCheckedAt`/`lastResponseTimeMs`/`lastError`/`lastReport`/
 * `lastMaintainedAt`/`needsAttention` get kept up to date — none of them
 * are set through a normal content save. `title` is a plain required
 * field, entered by hand like any other element's.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 *
 * @property array|null $lastReport
 * @property array|null $lastIncidents
 */
class Monitor extends Element {
    public const string STATUS_HEALTHY = 'healthy';
    public const string STATUS_UNREACHABLE = 'unreachable';

    /**
     * Bouy answered, but reported a `bouy.apiVersion` this Harbour doesn't
     * support — see `helpers\ApiCompatibility`/`PollingService::poll()`.
     * Deliberately distinct from `STATUS_UNREACHABLE`: the site is up and
     * Bouy responded, this Harbour just can't trust the shape of what it
     * said, so `lastReport`/`lastIncidents` are left at whatever they were
     * before (same "don't erase last known-good data" reasoning the
     * connection-failure branch already uses) rather than parsed.
     */
    public const string STATUS_INCOMPATIBLE = 'incompatible';

    /**
     * No update pending, or one is but the site hasn't gone stale yet —
     * see `PollingService::computeNeedsAttention()`.
     */
    public const string ATTENTION_NONE = 'none';

    /**
     * A non-critical update has been pending since before
     * `Settings::$staleMaintenanceDays`.
     */
    public const string ATTENTION_ELEVATED = 'elevated';

    /**
     * A critical (security) update is pending — urgent regardless of
     * staleness.
     */
    public const string ATTENTION_CRITICAL = 'critical';

    public string $baseUrl = '';

    /**
     * Base64-encoded ciphertext as stored in `harbour_monitors.apiKey` —
     * never the plaintext key. `encryptByKey()` returns raw binary, which
     * doesn't survive a round trip through a text column unencoded.
     * Populated as-is when an element query hydrates this from the
     * database, and written as-is by `afterSave()`; the only place it's
     * ever replaced with a *new* ciphertext is `beforeSave()`, and only
     * when `$_newApiKey` was actually posted. See `getApiKey()`/
     * `setNewApiKey()`.
     */
    public string $apiKey = '';

    public string $lastStatus = self::STATUS_UNREACHABLE;
    public ?DateTime $lastCheckedAt = null;
    public ?int $lastResponseTimeMs = null;
    public ?string $lastError = null;
    public ?DateTime $lastMaintainedAt = null;
    public string $needsAttention = self::ATTENTION_NONE;

    /**
     * Consecutive failed polls, reset to `0` on any success — see
     * `PollingService::updateFailureStreak()`. Doesn't gate anything on
     * its own (tracking `$currentOutage` starts on the very first
     * failure, not once this crosses some threshold — see
     * `PollingService::trackCurrentOutage()`); kept as a simple running
     * count in case something else wants to key off it later (e.g. a
     * "needs attention" signal), not a historical total.
     */
    public int $consecutiveFailureCount = 0;

    private ?array $_lastReport = null;
    private bool $_lastReportLoaded = false;
    private ?array $_lastIncidents = null;
    private bool $_lastIncidentsLoaded = false;
    private ?array $_currentOutage = null;
    private bool $_currentOutageLoaded = false;

    /**
     * Plaintext API key as typed into the edit screen's "API key" field —
     * write-only, never persisted directly. Blank means "leave the
     * existing key unchanged", which is also why this (not `apiKey`
     * itself) is what the "required" validation below checks.
     */
    private ?string $_newApiKey = null;

    public static function displayName(): string { return Craft::t('harbour', 'Monitor'); }
    public static function lowerDisplayName(): string { return Craft::t('harbour', 'monitor'); }
    public static function pluralDisplayName(): string { return Craft::t('harbour', 'Monitors'); }
    public static function pluralLowerDisplayName(): string { return Craft::t('harbour', 'monitors'); }
    public static function refHandle(): ?string { return 'monitor'; }

    public static function hasTitles(): bool { return true; }
    public static function hasUris(): bool { return false; }
    public static function isLocalized(): bool { return false; }
    public static function hasStatuses(): bool { return true; }

    /**
     * @param User $user
     * @return bool
     */
    public function canView(User $user): bool {
        if (parent::canView($user)) return true;
        return $user->can('harbour:manage-monitors');
    }

    /**
     * @param User $user
     * @return bool
     */
    public function canSave(User $user): bool {
        if (parent::canSave($user)) return true;
        return $user->can('harbour:manage-monitors');
    }

    /**
     * @param User $user
     * @return bool
     */
    public function canDelete(User $user): bool {
        if (parent::canDelete($user)) return true;
        return $user->can('harbour:manage-monitors');
    }

    /**
     * @return string
     */
    public function getApiKey(): string {
        if ($this->apiKey === '') return '';

        $ciphertext = base64_decode($this->apiKey, true);

        if ($ciphertext === false) return '';

        return Craft::$app->getSecurity()->decryptByKey($ciphertext) ?: '';
    }

    /**
     * @return string|null
     */
    public function getNewApiKey(): ?string {
        return $this->_newApiKey;
    }

    /**
     * Headers every outbound call to this monitor's Bouy endpoints sends
     * the key on. Deliberately not `Authorization: Bearer` — most shared
     * hosts strip that header before PHP ever sees it unless
     * `PassCGIHeaders`/`CGIPassAuth` is enabled, something this plugin's
     * admin has no control over on the *monitored* site. `X-Bouy-Api-Key`
     * is a plain custom header, which hosts don't strip the same way, so
     * it's the only one sent. The name is duplicated in Bouy's
     * `ApiKeyService::HEADER` rather than shared, since Harbour and Bouy
     * are independent packages.
     *
     * @return array<string, string>
     */
    public function getAuthHeaders(): array {
        return ['X-Bouy-Api-Key' => $this->getApiKey()];
    }

    /**
     * @param string|null $value
     * @return void
     */
    public function setNewApiKey(?string $value): void {
        $this->_newApiKey = $value;
    }

    /**
     * `MonitorQuery::beforePrepare()` deliberately doesn't select this —
     * see its own docblock — so an element hydrated straight from a query
     * won't have it yet. Lazily pulled in on first access, one small
     * single-row query per monitor that actually asks for it, rather than
     * every row of every listing carrying this JSON blob through Craft's
     * element-query sort step.
     *
     * @return array|null
     */
    public function getLastReport(): ?array {
        if (!$this->_lastReportLoaded && $this->id !== null) {
            $this->setLastReport(static::lazyColumn($this->id, 'lastReport'));
        }

        return $this->_lastReport;
    }

    /**
     * @param array|string|null $value
     * @return void
     */
    public function setLastReport(array|string|null $value): void {
        if (\is_string($value)) $value = Json::decode($value);

        $this->_lastReport = $value;
        $this->_lastReportLoaded = true;
    }

    /**
     * Same lazy-load reasoning as {@see getLastReport()}.
     *
     * @return array|null
     */
    public function getLastIncidents(): ?array {
        if (!$this->_lastIncidentsLoaded && $this->id !== null) {
            $this->setLastIncidents(static::lazyColumn($this->id, 'lastIncidents'));
        }

        return $this->_lastIncidents;
    }

    /**
     * @param array|string|null $value
     * @return void
     */
    public function setLastIncidents(array|string|null $value): void {
        if (\is_string($value)) $value = Json::decode($value);

        $this->_lastIncidents = $value;
        $this->_lastIncidentsLoaded = true;
    }

    /**
     * This monitor's outage episodes — `{startedAt, endedAt}` pairs,
     * In-flight outage `PollingService::poll()` is currently watching —
     * `null` while this monitor is healthy, else
     * `{startedAt, initialStage, initialHttpStatus, lastStage, lastHttpStatus, lastMessage}`.
     * This is deliberately transient and Harbour-local, not a table of
     * its own: the *permanent* record of a completed outage lives on
     * Bouy's own `bouy_downtime` (reported there the moment this clears
     * — see `PollingService::updateFailureStreak()`), the same "Bouy
     * owns this site's own data" split every other signal already
     * follows. Same lazy-load-on-demand reasoning as `getLastReport()`/
     * `getLastIncidents()` — kept off `MonitorQuery`'s eager select list.
     *
     * @return array{startedAt: string, initialStage: string, initialHttpStatus: int|null, lastStage: string, lastHttpStatus: int|null, lastMessage: string|null}|null
     */
    public function getCurrentOutage(): ?array {
        if (!$this->_currentOutageLoaded && $this->id !== null) {
            $this->setCurrentOutage(static::lazyColumn($this->id, 'currentOutage'));
        }

        return $this->_currentOutage;
    }

    /**
     * @param array|string|null $value
     * @return void
     */
    public function setCurrentOutage(array|string|null $value): void {
        if (\is_string($value)) $value = Json::decode($value);

        $this->_currentOutage = $value;
        $this->_currentOutageLoaded = true;
    }

    /**
     * @param int $id
     * @param string $column
     * @return string|null
     */
    private static function lazyColumn(int $id, string $column): ?string {
        return (new Query())
            ->select([$column])
            ->from([Table::HARBOUR_MONITORS])
            ->where(['id' => $id])
            ->scalar() ?: null;
    }

    /**
     * @return array
     */
    public static function statuses(): array {
        return [
            self::STATUS_HEALTHY => ['label' => Craft::t('harbour', 'Healthy'), 'color' => Color::Teal],
            self::STATUS_UNREACHABLE => ['label' => Craft::t('harbour', 'Unreachable'), 'color' => Color::Red],
            self::STATUS_INCOMPATIBLE => ['label' => Craft::t('harbour', 'Incompatible'), 'color' => Color::Violet],
            self::STATUS_DISABLED => ['label' => Craft::t('app', 'Disabled'), 'color' => Color::Gray],
        ];
    }

    /**
     * @return string|null
     */
    public function getStatus(): ?string {
        if (($this->getIsDraft() && !$this->isProvisionalDraft) || $this->archived) return parent::getStatus();

        if (!$this->enabled) return self::STATUS_DISABLED;

        return $this->lastStatus;
    }

    /**
     * @return MonitorQuery
     */
    public static function find(): ElementQueryInterface {
        return Craft::createObject(MonitorQuery::class, [static::class]);
    }

    /**
     * @return string[]
     */
    protected static function defineSearchableAttributes(): array {
        return ['baseUrl'];
    }

    /**
     * @param string $context
     * @return array[]
     */
    protected static function defineSources(string $context): array {
        $statusCounts = static::find()->statusCounts();

        $sources = [
            [
                'key' => 'all',
                'label' => Craft::t('harbour', 'All monitors'),
                'badgeCount' => (int) static::find()->count(),
            ],
        ];

        $sources[] = ['heading' => Craft::t('harbour', 'Health')];

        foreach ([self::STATUS_HEALTHY, self::STATUS_UNREACHABLE, self::STATUS_INCOMPATIBLE] as $handle) {
            $def = self::statuses()[$handle];

            $sources[] = [
                'key' => "status:{$handle}",
                'label' => $def['label'],
                'status' => $def['color']->value,
                'badgeCount' => $statusCounts[$handle] ?? 0,
                'criteria' => ['status' => $handle],
            ];
        }

        return $sources;
    }

    /**
     * @return array
     */
    protected static function defineSortOptions(): array {
        return [
            'title' => Craft::t('harbour', 'Name'),
            'lastCheckedAt' => Craft::t('harbour', 'Last poll'),
            'lastResponseTimeMs' => Craft::t('harbour', 'Poll latency'),
            'lastMaintainedAt' => Craft::t('harbour', 'Maintenance'),
        ];
    }

    /**
     * @return array
     */
    protected static function defineTableAttributes(): array {
        return [
            // Not in `defineDefaultTableAttributes()` — the title cell's
            // own native status dot (from `hasStatuses()`) already shows
            // this; still selectable here for anyone who wants the full
            // pill as its own column too.
            'status' => ['label' => Craft::t('harbour', 'Status')],
            'updates' => ['label' => Craft::t('harbour', 'Updates')],
            'vulnerabilities' => ['label' => Craft::t('harbour', 'Vulnerabilities')],
            'unresolvedIncidents' => ['label' => Craft::t('harbour', 'Errors')],
            // "(30d)" — `uptimeHtml()`'s own figure is Bouy's rolling
            // 30-day number (`report.uptime.percent`), a different window
            // (and a different computation entirely) from the Uptime
            // tab's own stat tile, which defaults to the past 90 days
            // (see `MonitorsController::actionDowntimeStats()`) and lets
            // an admin pick any range — left unlabeled, the two read as
            // the same number disagreeing rather than two different
            // questions.
            'uptime' => ['label' => Craft::t('harbour', 'Uptime (30d)')],
            'responseTime' => ['label' => Craft::t('harbour', 'AVG response')],
            'phpVersion' => ['label' => Craft::t('harbour', 'PHP')],
            'databaseVersion' => ['label' => Craft::t('harbour', 'Database')],
            'lastMaintainedAt' => ['label' => Craft::t('harbour', 'Maintenance')],
            'lastResponseTimeMs' => ['label' => Craft::t('harbour', 'Poll latency')],
            'lastCheckedAt' => ['label' => Craft::t('harbour', 'Last poll')],
            'baseUrl' => ['label' => Craft::t('harbour', 'Base URL')],
        ];
    }

    /**
     * @param string $source
     * @return string[]
     */
    protected static function defineDefaultTableAttributes(string $source): array {
        return [
            'updates', 'vulnerabilities', 'unresolvedIncidents', 'uptime', 'responseTime',
            'phpVersion', 'databaseVersion', 'lastMaintainedAt', 'lastCheckedAt', 'baseUrl',
        ];
    }

    /**
     * Same set as {@see defineTableAttributes()} minus `status` — cards
     * already show that as the status indicator next to the title, same
     * reasoning core's own `Element::defineCardAttributes()` gives for
     * leaving it out.
     *
     * @return array
     */
    protected static function defineCardAttributes(): array {
        return array_merge(parent::defineCardAttributes(), [
            'updates' => ['label' => Craft::t('harbour', 'Updates')],
            'vulnerabilities' => ['label' => Craft::t('harbour', 'Vulnerabilities')],
            'unresolvedIncidents' => ['label' => Craft::t('harbour', 'Errors')],
            'uptime' => ['label' => Craft::t('harbour', 'Uptime (30d)')],
            'responseTime' => ['label' => Craft::t('harbour', 'AVG response')],
            'phpVersion' => ['label' => Craft::t('harbour', 'PHP')],
            'databaseVersion' => ['label' => Craft::t('harbour', 'Database')],
            'lastMaintainedAt' => ['label' => Craft::t('harbour', 'Maintenance')],
            'lastResponseTimeMs' => ['label' => Craft::t('harbour', 'Poll latency')],
            'lastCheckedAt' => ['label' => Craft::t('harbour', 'Last poll')],
            'baseUrl' => ['label' => Craft::t('harbour', 'Base URL')],
        ]);
    }

    /**
     * @return string[]
     */
    protected static function defineDefaultCardAttributes(): array {
        return ['updates', 'vulnerabilities', 'unresolvedIncidents', 'uptime', 'responseTime', 'phpVersion', 'databaseVersion', 'lastMaintainedAt', 'lastCheckedAt', 'baseUrl'];
    }

    /**
     * Every column this element itself renders content for that should
     * also get the `.harbour-metric-frame` hairline border (see
     * {@see metricFrameHtml()}) — everything except the last three
     * columns in `defineDefaultTableAttributes()`'s own order
     * (`lastMaintainedAt`/`lastCheckedAt`/`baseUrl`, i.e. "Maintenance"/
     * "Last poll"/"Base URL"), which stay plain text, and Craft's own
     * native `status` column, which is core's own status-label chip and
     * not ours to re-skin either way.
     */
    private const array OWN_TABLE_ATTRIBUTES = [
        'updates', 'vulnerabilities', 'phpVersion', 'databaseVersion',
        'uptime', 'unresolvedIncidents', 'responseTime', 'lastResponseTimeMs',
    ];

    /**
     * @inheritdoc
     */
    protected function attributeHtml(string $attribute): string {
        $html = match ($attribute) {
            'updates' => $this->updatesBadgeHtml(),
            'vulnerabilities' => $this->vulnerabilitiesHtml(),
            'phpVersion' => $this->phpVersionHtml(),
            'databaseVersion' => $this->databaseVersionHtml(),
            'lastMaintainedAt' => $this->lastMaintainedAt
                ? Html::encode(Craft::$app->getFormatter()->asRelativeTime($this->lastMaintainedAt))
                : Html::encode(Craft::t('harbour', 'Never')),
            'uptime' => $this->uptimeHtml(),
            'unresolvedIncidents' => $this->unresolvedIncidentsHtml(),
            'responseTime' => $this->responseTimeHtml(),
            'lastResponseTimeMs' => $this->lastResponseTimeMs !== null
                ? Html::encode(Craft::t('harbour', '{ms} ms', ['ms' => $this->lastResponseTimeMs]))
                : '',
            'lastCheckedAt' => $this->nowrapHtml($this->lastCheckedAt
                ? Craft::$app->getFormatter()->asRelativeTime($this->lastCheckedAt)
                : Craft::t('harbour', 'Never')),
            // Craft's own "URI" column treatment (`.go`'s external-link
            // styling, `target="_blank"`) — same helper core uses for
            // Entries' own URI attribute, just pointed at this monitor's
            // `baseUrl` as both the link text and the destination.
            'baseUrl' => Html::tag('span', ElementHelper::uriAttributeHtml($this->baseUrl, $this->baseUrl), ['class' => 'harbour-nowrap']),
            default => parent::attributeHtml($attribute),
        };

        if (!in_array($attribute, self::OWN_TABLE_ATTRIBUTES, true)) return $html;

        // Four of these columns jump straight to the tab that actually
        // has more detail on the same number — "Updates" to the Software
        // tab, "Uptime"/"AVG response"/"Errors" to the tabs their own
        // field/chart lives on — so a row here doubles as a shortcut
        // into the element itself, same as clicking its title would.
        // "Vulnerabilities" opens its own slideout instead of navigating
        // (see `vulnerabilitiesHtml()`'s own `$dataAttributes`) since
        // that detail was never a full page of its own. Every other
        // framed column here is just a value, not a shortcut to
        // anywhere more specific than the row it's already on.
        [$href, $dataAttributes] = match ($attribute) {
            'updates' => [UrlHelper::cpUrl("harbour/monitors/{$this->id}/software"), []],
            'uptime' => [UrlHelper::cpUrl("harbour/monitors/{$this->id}/uptime"), []],
            'responseTime' => [UrlHelper::cpUrl("harbour/monitors/{$this->id}/performance"), []],
            'unresolvedIncidents' => [UrlHelper::cpUrl("harbour/monitors/{$this->id}/incidents"), []],
            // Same trigger `Vulnerabilities::summaryHtml()`'s own
            // (now-removed) "Details" button used to carry — see that
            // method's docblock. `Vulnerabilities::registerSlideoutJs()`'s
            // delegated click listener matches via `closest()`, so it
            // doesn't care that this attribute now lives on the frame
            // div instead of a button inside it.
            'vulnerabilities' => [null, ['harbour-vulnerabilities' => '1', 'element-id' => $this->id, 'params' => []]],
            default => [null, []],
        };

        return $this->metricFrameHtml($html, $href, $dataAttributes);
    }

    /**
     * Wraps already-built column HTML in the same hairline rounded
     * border + minimum height every {@see OWN_TABLE_ATTRIBUTES} column
     * shares (`.harbour-metric-frame`) — skipped for an empty cell (no
     * data yet), since an empty bordered box would just be dead chrome
     * rather than a value worth framing.
     *
     * `$href`/`$dataAttributes` make the frame itself the clickable
     * surface — a real link (rendered as an `<a>` rather than a `<div>`)
     * for `$href`, or `Vulnerabilities::registerSlideoutJs()`'s
     * delegated click listener (which matches via `closest()`, so it
     * doesn't care which element in particular carries its
     * `data-harbour-vulnerabilities` attribute) for `$dataAttributes`.
     * Either one gets both `.harbour-metric-frame--clickable` and
     * `.harbour-metric-frame--link` — the same blue hover border every
     * other clickable frame on this index uses, whether it's a real
     * navigation link or the "Vulnerabilities" slideout trigger — so a
     * glance at the row already shows which boxes are shortcuts and
     * which are just values.
     *
     * @param string $html
     * @param string|null $href
     * @param array<string, mixed> $dataAttributes
     * @return string
     */
    private function metricFrameHtml(string $html, ?string $href = null, array $dataAttributes = []): string {
        if ($html === '') return '';

        // `.harbour-metric-frame`/`.harbour-metric-frame--clickable`
        // (admin.scss) aren't registered by default on the element
        // index — safe to call on every row, Yii dedupes a repeat
        // `registerCssFile()` by path.
        Harbour::getInstance()->registerSharedCss();

        $clickable = $href !== null || !empty($dataAttributes);
        $class = $clickable
            ? ['harbour-metric-frame', 'harbour-metric-frame--clickable', 'harbour-metric-frame--link']
            : ['harbour-metric-frame'];

        if ($href !== null) {
            return Html::tag('a', $html, ['href' => $href, 'class' => $class]);
        }

        // `role="button"` isn't just semantics here — it's also what
        // keeps this frame from being swallowed by the element index's
        // own row-selection click handler (`BaseElementIndexView.js`'s
        // `Garnish.Select` filters out `a[href]`/`.toggle`/`.btn`/
        // `[role=button]` clicks before treating one as "select this
        // row"). An `<a href>` frame already qualifies via the first of
        // those; this `<div>` one (the "Vulnerabilities" slideout
        // trigger) doesn't carry any of the other three without it.
        $attributes = array_filter(['class' => $class, 'data' => $dataAttributes]);
        if (!empty($dataAttributes)) $attributes['role'] = 'button';

        return Html::tag('div', $html, $attributes);
    }

    /**
     * Wraps already-plain-text `$text` in a `white-space: nowrap` span
     * (`.harbour-nowrap`, admin.scss) — the "Errors", "Last poll", and
     * "Base URL" columns all want this, so a shared helper rather than
     * three near-identical `Html::tag()` calls.
     *
     * @param string $text
     * @return string
     */
    private function nowrapHtml(string $text): string {
        Harbour::getInstance()->registerSharedCss();

        return Html::tag('span', Html::encode($text), ['class' => 'harbour-nowrap']);
    }

    /**
     * "Updates" column/card value — one status chip per pending-update
     * severity (major/minor/patch) across every outdated *direct*
     * composer/npm dependency, Craft itself and every installed plugin
     * included (both are already rows in that same package list by the
     * time Bouy counts them — see `Bouy\PackagesService::refresh()`'s
     * merge of Craft's own update feed onto the matching composer
     * package row), plus any PHP/database platform bump (see
     * {@see getPlatformUpdateBumpCounts()}) folded into the same tally —
     * the Software tab's own Platform table is a separate table from its
     * Packages one, but this one column doesn't give platform bumps a
     * badge of their own, same reasoning `services\DigestService`'s own
     * "Pending updates" row already follows. A single green "Up to date"
     * chip when nothing's pending at all.
     *
     * Leads with a dark-red "Critical" chip whenever `$needsAttention`
     * is already `ATTENTION_CRITICAL` — the exact same tier
     * `PollingService::computeNeedsAttention()` writes (any critical
     * OSV/NVD vulnerability, composer/npm/platform alike, or any
     * craft/plugin release Craft's own feed marked critical), not a
     * second computation of its own. One source of truth for "this
     * monitor needs action right now" rather than this column
     * potentially disagreeing with the sources sidebar's own "Security
     * update needed" source. Shown alongside the major/minor/patch
     * chips when there both are pending bumps *and* something critical,
     * and alone (no "Up to date" alongside it) when the critical signal
     * is purely vulnerability-driven with no version bump pending at all.
     *
     * @return string
     */
    private function updatesBadgeHtml(): string {
        if ($this->getLastReport() === null) return '';

        $packageCounts = $this->getUpdateBumpCounts();
        $platformCounts = $this->getPlatformUpdateBumpCounts();
        $counts = [
            'major' => $packageCounts['major'] + $platformCounts['major'],
            'minor' => $packageCounts['minor'] + $platformCounts['minor'],
            'patch' => $packageCounts['patch'] + $platformCounts['patch'],
        ];
        $isCritical = $this->needsAttention === self::ATTENTION_CRITICAL;

        if (array_sum($counts) === 0 && !$isCritical) {
            return Cp::statusLabelHtml(['color' => Color::Teal, 'label' => Craft::t('harbour', 'Up to date')]);
        }

        $colors = ['major' => Color::Red, 'minor' => Color::Orange, 'patch' => Color::Gray];

        $chips = [];

        // The same `Cp::statusLabelHtml()` chip the three below use —
        // not a bespoke one — just wrapped in `.harbour-critical-chip`
        // (admin.scss) so CSS can override its background to a solid
        // dark red and drop the dot, without touching how every other
        // `Color::Red` status label renders elsewhere in the CP. Native
        // `statusLabelHtml()` has no slot for a caller-supplied class on
        // its own wrapper, so wrapping its output is the only way to
        // scope that override to just this one chip.
        if ($isCritical) {
            $chips[] = Html::tag('span', Cp::statusLabelHtml([
                'color' => Color::Red,
                'label' => Craft::t('harbour', 'Critical'),
            ]), ['class' => 'harbour-critical-chip']);
        }

        foreach (['major', 'minor', 'patch'] as $type) {
            if ($counts[$type] === 0) continue;

            $chips[] = Cp::statusLabelHtml(['color' => $colors[$type], 'label' => $this->bumpCountLabel($type, $counts[$type])]);
        }

        // `.harbour-update-chips` (admin.scss) isn't registered by default
        // on the element index the way it is on this monitor's own edit
        // screen (see `getSidebarHtml()`) — safe to call on every row,
        // Yii dedupes a repeat `registerCssFile()` by path.
        Harbour::getInstance()->registerSharedCss();

        return Html::tag('div', implode('', $chips), ['class' => 'harbour-update-chips']);
    }

    /**
     * Public counterpart of {@see updatesBadgeHtml()}'s own tally —
     * `services\DigestService` needs the same per-severity pending-update
     * count for the daily digest email, without a second pass over
     * `lastReport` duplicating what this already computes.
     *
     * Reads Bouy's own pre-counted `packages.updateCounts` straight off
     * the already-polled `lastReport` blob — see `Bouy\PackagesService::
     * getSummaryCounts()`, the one place this is actually computed, for
     * why that (not a second pass over `report.craft`/`report.plugins`
     * here) is the single correct source for this count. Zeroed out for
     * a monitor with no report yet.
     *
     * @return array{major: int, minor: int, patch: int}
     */
    public function getUpdateBumpCounts(): array {
        $report = $this->getLastReport();

        return array_merge(['major' => 0, 'minor' => 0, 'patch' => 0], $report['packages']['updateCounts'] ?? []);
    }

    /**
     * This monitor's PHP/database platform components, bumped into the
     * same major/minor/patch shape {@see getUpdateBumpCounts()} already
     * returns for Composer/npm/Craft/plugins — both `updatesBadgeHtml()`
     * and `services\DigestService`'s own "Pending updates" row fold this
     * straight into that same tally rather than giving platform bumps a
     * badge of their own. Classified by the same `PackageUpdates::kind()`
     * every other update badge in this plugin uses, diffed against
     * whichever of a component's two "newer version" fields `Settings::
     * $phpVersionTracking`/`$mysqlVersionTracking` picks (see
     * `PlatformVersionTracking::latestVersionToCompare()`, the same
     * helper `MonitorsController::actionPlatform()`'s own "Platform"
     * table reads) — so a newer major/minor line most hosting providers
     * won't offer for a long time, if ever, never shows up here under
     * `PATCH` tracking (the default), only an actual same-line patch
     * does.
     *
     * Unlike every other value this element renders, this one needs a
     * live Bouy fetch: `lastReport`'s own cached `platform.components`
     * carries `latestVersion` but not `latestPatchVersion` (Bouy only
     * computes that for its dedicated `/actions/bouy/platform` endpoint,
     * not the combined status report `PollingService::poll()` reads), so
     * there's no way to honor `PATCH` tracking from cached data alone.
     * Cached here for 5 minutes — same `CACHE_DURATION` `DowntimeService`/
     * `ResponseTimeService` already use for their own live-fetch-backed
     * values — rather than one live request per element-index row on
     * every page load.
     *
     * A critical platform vulnerability is deliberately not counted here
     * at all — that's `updatesBadgeHtml()`'s own `$isCritical`, via
     * `$this->needsAttention` (see `PollingService::
     * computeNeedsAttention()`), the exact same way a critical *package*
     * vulnerability never shows up in a bump count either.
     *
     * @return array{major: int, minor: int, patch: int}
     */
    public function getPlatformUpdateBumpCounts(): array {
        $zeroCounts = ['major' => 0, 'minor' => 0, 'patch' => 0];

        if ($this->getLastReport() === null) return $zeroCounts;

        return Craft::$app->getCache()->getOrSet(
            "harbour_platform_update_counts_{$this->id}",
            function () use ($zeroCounts): array {
                $report = Harbour::getInstance()->getPlatform()->getReport($this);

                if ($report === null) return $zeroCounts;

                $counts = $zeroCounts;

                foreach ($report['components'] ?? [] as $component) {
                    $latest = PlatformVersionTracking::latestVersionToCompare($component);

                    if ($latest === null || !version_compare($latest, $component['installedVersion'], '>')) continue;

                    $kind = PackageUpdates::kind($component['installedVersion'], $latest);
                    if ($kind !== null) $counts[$kind]++;
                }

                return $counts;
            },
            300,
        );
    }

    /**
     * @param string $type One of `'major'`, `'minor'`, `'patch'`.
     * @param int $count
     * @return string
     */
    private function bumpCountLabel(string $type, int $count): string {
        return match ($type) {
            'major' => Craft::t('harbour', '{count} major', ['count' => $count]),
            'minor' => Craft::t('harbour', '{count} minor', ['count' => $count]),
            default => Craft::t('harbour', '{count} patch', ['count' => $count]),
        };
    }

    /**
     * "Errors" column/card value — a single chip counting
     * `lastIncidents` entries whose `resolutionStatus` is still
     * Unresolved. Deliberately *not* `resolvedAt === null` — true for
     * both Unresolved and Ignored, and an Ignored incident (no feasible
     * fix, e.g. a DB transaction failing once or twice a month) is
     * exactly the kind of thing this count shouldn't keep nagging about.
     * `lastIncidents` is the same bounded JSON snapshot `PollingService::
     * pollIncidents()` already keeps in sync on every poll (see
     * `getLastIncidents()`), so this costs one lazy single-row query per
     * visible row, never a live call to Bouy.
     *
     * @return string
     */
    private function unresolvedIncidentsHtml(): string {
        $incidents = $this->getLastIncidents();

        if ($incidents === null) return '';

        $count = \count(array_filter(
            $incidents,
            static fn(array $incident): bool => ($incident['resolutionStatus'] ?? IncidentResolutionStatus::UNRESOLVED) === IncidentResolutionStatus::UNRESOLVED,
        ));

        if ($count === 0) return Vulnerabilities::noneIndicatorHtml();

        return $this->nowrapHtml(Craft::t('harbour', '{count} unresolved', ['count' => $count]));
    }

    /**
     * "Vulnerabilities" column/card value — plain text totaling
     * `packages.vulnerabilityCount` (composer/npm, see `Bouy\
     * PackagesService::getSummaryCounts()`) and every `platform.
     * components[].vulnerabilities.count` (PHP/database, see `Bouy\
     * PlatformService::auditComponent()`) — both already riding along in
     * `lastReport`, so this is zero extra calls, same as every other
     * value on this element. Rendering itself (total + severity range,
     * or {@see Vulnerabilities::noneIndicatorHtml()}) is shared with the
     * Software tab's own per-row vulnerability summaries — see
     * `Vulnerabilities::summaryHtml()`. No "Details" button here
     * (`showDetailsButton: false`) — `attributeHtml()` makes the whole
     * `.harbour-metric-frame` the slideout trigger instead, the same
     * attributes that button would otherwise have carried.
     *
     * @return string
     */
    private function vulnerabilitiesHtml(): string {
        if ($this->getLastReport() === null) return '';

        Vulnerabilities::registerSlideoutJs();

        return Vulnerabilities::summaryHtml($this->getVulnerabilitySeverityCounts(), $this->id, showDetailsButton: false);
    }

    /**
     * Public counterpart of {@see vulnerabilitiesHtml()}'s own tally —
     * `services\DigestService` needs the same five-tier total for the
     * daily digest email, without a second pass over `lastReport`
     * duplicating what this already computes.
     *
     * Merges `packages.severityCounts` (composer/npm, see `Bouy\
     * PackagesService::getSummaryCounts()`) with every `platform.
     * components[].vulnerabilities` breakdown (PHP/database, see `Bouy\
     * PlatformService::auditComponent()`) into one five-tier total —
     * both sources already share the same `critical`/`high`/`medium`/
     * `low`/`unknown` vocabulary, so this is a plain sum, no renaming.
     * Zeroed out for a monitor with no report yet.
     *
     * @return array{critical: int, high: int, medium: int, low: int, unknown: int}
     */
    public function getVulnerabilitySeverityCounts(): array {
        $report = $this->getLastReport();
        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];

        if ($report === null) return $counts;

        foreach ($report['packages']['severityCounts'] ?? [] as $tier => $count) {
            if (isset($counts[$tier])) $counts[$tier] += $count;
        }

        foreach ($report['platform']['components'] ?? [] as $component) {
            $vulnerabilities = $component['vulnerabilities'] ?? [];

            $counts['critical'] += $vulnerabilities['criticalCount'] ?? 0;
            $counts['high'] += $vulnerabilities['highCount'] ?? 0;
            $counts['medium'] += $vulnerabilities['mediumCount'] ?? 0;
            $counts['low'] += $vulnerabilities['lowCount'] ?? 0;
            $counts['unknown'] += $vulnerabilities['unknownCount'] ?? 0;
        }

        return $counts;
    }

    /**
     * "PHP" column/card value — the `platform.components` entry whose
     * `product` is `'php'` (see Bouy's `PlatformService::PRODUCTS`/
     * `auditComponent()`), rendered via {@see platformComponentHtml()}.
     * Blank until this monitor's next poll picks up `platform` — added
     * to the status payload after monitors already existed, so an older
     * cached `lastReport` simply won't have it yet.
     *
     * @return string
     */
    private function phpVersionHtml(): string {
        return $this->platformComponentHtml($this->platformComponent('php'));
    }

    /**
     * "Database" column/card value — whichever `platform.components`
     * entry *isn't* PHP (MySQL/MariaDB/PostgreSQL — see Bouy's
     * `PlatformService::PRODUCTS`), rendered via
     * {@see platformComponentHtml()}. A monitored site runs exactly one
     * database engine, so unlike `phpVersionHtml()` this can't just
     * match a fixed `product` value — it has to exclude PHP instead.
     *
     * @return string
     */
    private function databaseVersionHtml(): string {
        $report = $this->getLastReport();
        $components = $report['platform']['components'] ?? [];

        $database = null;
        foreach ($components as $component) {
            if (($component['product'] ?? null) !== 'php') {
                $database = $component;
                break;
            }
        }

        return $this->platformComponentHtml($database);
    }

    /**
     * @param string $product One of Bouy's `PlatformService::PRODUCTS` keys, lowercased (e.g. `'php'`).
     * @return array{product: string, label: string, installedVersion: string, status: string, eol: string|false}|null
     */
    private function platformComponent(string $product): ?array {
        $report = $this->getLastReport();
        $components = $report['platform']['components'] ?? [];

        foreach ($components as $component) {
            if (($component['product'] ?? null) === $product) return $component;
        }

        return null;
    }

    /**
     * Two lines — version on its own line (labeled plainly "Version:"
     * rather than the component's own `label`, since each of
     * `phpVersionHtml()`/`databaseVersionHtml()` now has its own column
     * header naming which component it is), the support phrase (plus
     * duration) directly underneath via `PlatformSupport::
     * statusLineHtml()`, the same line the Software tab's own Platform
     * table's "Support" column shows — e.g.:
     *
     * ```
     * Version: 8.4.18
     * ACTIVE SUPPORT 2YRS      (green)
     * ```
     *
     * @param array{installedVersion: string, status: string, eol: string|false}|null $component `null` for a monitor whose poll hasn't reported this component (yet, or a site with no database audit available).
     * @return string
     */
    private function platformComponentHtml(?array $component): string {
        if ($component === null) return '';

        $version = Html::tag('strong', Html::encode($component['installedVersion'] ?? ''));
        $versionLine = Html::tag('div', Html::encode(Craft::t('harbour', 'Version:')) . ' ' . $version);

        // `.harbour-platform-component` (admin.scss) isn't registered by
        // default on the element index — safe to call on every row, Yii
        // dedupes a repeat `registerCssFile()` by path. The hairline
        // border frame itself comes from `attributeHtml()`'s own
        // `metricFrameHtml()` wrap, not from this method.
        Harbour::getInstance()->registerSharedCss();

        return Html::tag('div', $versionLine . PlatformSupport::statusLineHtml($component), [
            'class' => 'harbour-platform-component',
        ]);
    }

    /**
     * "Uptime" column/card value — `uptime.percent`, a rolling 30-day
     * figure Bouy computes locally from its own completed-outage table
     * (see `Bouy\DowntimeService::uptimePercent()`) and folds into the
     * status payload every poll already carries.
     *
     * @return string
     */
    private function uptimeHtml(): string {
        $report = $this->getLastReport();

        if ($report === null) return '';

        $percent = $report['uptime']['percent'] ?? null;

        if ($percent === null) return '';

        // `.harbour-metric-value` (admin.scss) isn't registered by
        // default on the element index — safe to call on every row, Yii
        // dedupes a repeat `registerCssFile()` by path.
        Harbour::getInstance()->registerSharedCss();

        return Html::tag('span', Html::encode(sprintf('%.2f%%', $percent)), ['class' => 'harbour-metric-value']);
    }

    /**
     * "AVG response" column/card value — `responseTime.avgMs` in the
     * same plain small text + bold number shape the "PHP"/"Database"
     * version columns use (`platformComponentHtml()`'s own version
     * line), rather than the "Uptime" column's bigger `.harbour-metric-
     * value` text — every column on this index now shares the same
     * `.harbour-metric-frame` border (see `attributeHtml()`), but this
     * one's own *inner* text still reads as a sibling of the version
     * columns rather than a second "big number" like Uptime.
     * `p50Ms`/`p90Ms`/`p99Ms` siblings underneath stay styled the same
     * as the "Platform" column's support line (`.harbour-platform-
     * status` — small, uppercase, muted). All four
     * are computed by Bouy over a fixed recent window (see `Bouy\
     * ResponseTimeService::summaryForRange()`) and folded into the status
     * payload every poll already carries — not this monitor's own poll
     * latency (`lastResponseTimeMs`, a different column), but real
     * visitors' full-page-load timing.
     *
     * @return string
     */
    private function responseTimeHtml(): string {
        $report = $this->getLastReport();

        if ($report === null) return '';

        $responseTime = $report['responseTime'] ?? null;

        if ($responseTime === null || ($responseTime['sampleCount'] ?? 0) === 0) return '';

        Harbour::getInstance()->registerSharedCss();

        $avgMs = Html::tag('strong', Html::encode(Craft::t('harbour', '{ms} ms', ['ms' => $responseTime['avgMs']])));
        $avg = Html::tag('div', Html::encode(Craft::t('harbour', 'Avg:')) . ' ' . $avgMs);

        $percentiles = Html::tag('div', implode('', [
            $this->percentileValueHtml('P50', $responseTime['p50Ms']),
            $this->percentileValueHtml('P90', $responseTime['p90Ms']),
            $this->percentileValueHtml('P99', $responseTime['p99Ms']),
        ]), ['class' => 'harbour-response-percentiles']);

        // The hairline border frame itself comes from `attributeHtml()`'s
        // own `metricFrameHtml()` wrap, not from this method.
        return Html::tag('div', $avg . $percentiles, ['class' => 'harbour-response-cell']);
    }

    /**
     * @param string $label
     * @param int $ms
     * @return string
     */
    private function percentileValueHtml(string $label, int $ms): string {
        return Html::tag('span', Html::encode(Craft::t('harbour', '{label} {ms}ms', ['label' => $label, 'ms' => $ms])), ['class' => 'harbour-platform-status']);
    }

    /**
     * @return array
     */
    protected function defineRules(): array {
        return array_merge(parent::defineRules(), [
            // Excluded from SCENARIO_ESSENTIALS, same reasoning as
            // `Payment::defineRules()` — so the first save of a brand-new
            // unpublished draft succeeds before the admin has filled in
            // either field yet.
            [['baseUrl'], 'required', 'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE]],
            [['newApiKey'], 'validateNewApiKeyRequired', 'on' => [self::SCENARIO_DEFAULT, self::SCENARIO_LIVE]],

            [['baseUrl'], 'string', 'max' => 255],
            [['baseUrl'], 'url', 'defaultScheme' => 'https'],
        ]);
    }

    /**
     * @param string $attribute
     * @return void
     */
    public function validateNewApiKeyRequired(string $attribute): void {
        if ($this->_newApiKey === '' && $this->apiKey === '') {
            $this->addError($attribute, Craft::t('harbour', 'An API key is required.'));
        }
    }

    /**
     * @return string
     */
    public function cpEditUrl(): string {
        return UrlHelper::cpUrl("harbour/monitors/{$this->id}");
    }

    /**
     * @return string
     */
    public function getPostEditUrl(): ?string {
        return UrlHelper::cpUrl('harbour/monitors');
    }

    /**
     * This monitor's standalone "Error monitoring" page — used by the
     * incident detail page's "Incidents" breadcrumb.
     *
     * @return string
     */
    public function getIncidentsUrl(): string {
        return UrlHelper::cpUrl("harbour/monitors/{$this->id}/incidents");
    }

    /**
     * @param Response $response
     * @param string $containerId
     * @return void
     */
    public function prepareEditScreen(Response $response, string $containerId): void {
        $response->crumbs([
            [
                'label' => Craft::t('harbour', 'Harbour'),
                'url' => UrlHelper::cpUrl('harbour'),
            ],
            [
                'label' => self::pluralDisplayName(),
                'url' => UrlHelper::cpUrl('harbour/monitors'),
            ],
            [
                // Same `elementChip()` treatment as this monitor's own crumb
                // on the incident detail page (`_incident.twig`), so its
                // status dot is visible here too — just without `hyperlink`,
                // since this crumb already points at the current page.
                // `title` defaults to null on `craft\base\Element` and is a
                // plain user-entered field here (see `getFieldLayout()`'s
                // `TitleField`) — a brand-new unpublished draft genuinely
                // has none yet, and a chip for a titleless element renders
                // oddly, so that case still falls back to plain text.
                ...($this->title !== null && $this->title !== '' ? [
                    'html' => Cp::elementChipHtml($this, ['showDraftName' => false, 'class' => 'chromeless']),
                ] : [
                    'label' => Craft::t('harbour', 'New monitor'),
                ]),
                'current' => true,
            ],
        ]);
    }

    /**
     * A brand-new monitor (still an unpublished draft) has nothing yet
     * for the Dashboard tab's tiles to show — none of that data can exist
     * before `baseUrl`/the API key are even saved and a first poll has
     * run — so only Settings is shown until then, same reasoning
     * `Payment`'s own field layout gates its email/amount inputs on
     * `getIsUnpublishedDraft()` for (just the inverse: here the *rest* of
     * the layout is what's gated).
     *
     * Just two tabs — Dashboard and Settings — rather than one tab per
     * chart area: Craft renders every field-layout tab server-side into
     * the same response regardless of which one is active, so a tab per
     * chart area used to mean every chart/table on the page initialized
     * and fetched its data on every load, whichever tab the user actually
     * looked at. The Dashboard tab's tiles (`MonitorDashboardField`) link
     * out to each chart area's own standalone page instead
     * (`MonitorsController::actionSoftware()`/`actionUptime()`/
     * `actionIncidents()`/`actionPerformance()`), so only the one chart
     * area a user actually opens ever loads its JS/data.
     *
     * @return FieldLayout|null
     */
    public function getFieldLayout(): ?FieldLayout {
        $layout = new FieldLayout(['type' => static::class]);

        $tabs = $this->getIsUnpublishedDraft()
            ? [$this->settingsTab($layout)]
            : [$this->dashboardTab($layout), $this->settingsTab($layout)];

        $layout->setTabs($tabs);

        return $layout;
    }

    /**
     * @param FieldLayout $layout
     * @return FieldLayoutTab
     */
    private function dashboardTab(FieldLayout $layout): FieldLayoutTab {
        $tab = new FieldLayoutTab(['name' => Craft::t('harbour', 'Dashboard'), 'layout' => $layout]);
        $tab->setElements([new MonitorDashboardField()]);

        return $tab;
    }

    /**
     * @param FieldLayout $layout
     * @return FieldLayoutTab
     */
    private function settingsTab(FieldLayout $layout): FieldLayoutTab {
        $tab = new FieldLayoutTab(['name' => Craft::t('harbour', 'Settings'), 'layout' => $layout]);
        $tab->setElements([new TitleField(), new MonitorFieldsField()]);

        return $tab;
    }

    /**
     * @param bool $static
     * @return string
     */
    public function getSidebarHtml(bool $static): string {
        // `connectionPaneHtml()` below uses `.harbour-connection-status`
        // from `admin.scss` — this sidebar renders on every load of this
        // element's edit screen (both its Dashboard and Settings tabs),
        // not just the chart pages that pull in the rest of that bundle
        // via `registerAdminAssets()`.
        Harbour::getInstance()->registerSharedCss();

        return $this->connectionPaneHtml($static) . parent::getSidebarHtml($static);
    }

    /**
     * @param bool $static
     * @return string
     */
    private function connectionPaneHtml(bool $static): string {
        $statusDef = self::statuses()[$this->getStatus()] ?? null;
        $badge = $statusDef ? Cp::statusLabelHtml(['color' => $statusDef['color'], 'label' => $statusDef['label']]) : '';
        $button = (!$static && $this->id) ? $this->testConnectionButtonHtml() : '';

        // A freshly created monitor sits at the default `lastStatus`
        // (`STATUS_UNREACHABLE`, see the property default above) until
        // something actually polls it — the next cron tick, or a manual
        // "Test" click. Rather than leave the user staring at an
        // unexplained "Unreachable" chip after saving one for the first
        // time, run that same test automatically, once, right here — see
        // `registerAutoTestConnectionJs()`. Gated on `baseUrl` being set
        // so this doesn't fire (and report a bogus failure) against the
        // still-blank draft `elements/create` navigates to before the
        // user has entered a URL at all — `baseUrl` is only `required`
        // once scenario is `SCENARIO_DEFAULT`/`SCENARIO_LIVE` (see
        // `defineRules()`), not on that first unsaved draft.
        if (!$static && $this->id && $this->baseUrl !== '' && $this->lastCheckedAt === null) {
            $this->registerAutoTestConnectionJs();
        }

        $checked = $this->lastCheckedAt
            ? Html::encode(Craft::$app->getFormatter()->asRelativeTime($this->lastCheckedAt))
            : Html::encode(Craft::t('harbour', 'Never'));

        // Same hand-rolled `dl.meta > .field > .heading/.input` shape (not
        // `Cp::metadataHtml()`'s read-only `.data` variant) core-seo-geo's
        // own Markdown sidebar pane uses — the Status row's chip + button
        // share one line via `.harbour-connection-status` (admin.scss),
        // the same `display: flex; justify-content: space-between` trick
        // their `.core-seo-geo-markdown-status` class uses for its own
        // status label + "Refresh" button.
        $meta = Html::tag('dl', $this->connectionFieldHtml('Status', Html::tag('div', $badge . $button, ['class' => 'harbour-connection-status']))
            . $this->connectionFieldHtml('Last checked', $checked), ['class' => 'meta']);

        return Html::tag('fieldset', Html::tag('legend', Craft::t('harbour', 'Connection'), ['class' => 'h6']) . $meta, ['class' => 'harbour-connection-pane']);
    }

    /**
     * One `.field` row of the Connection pane's `dl.meta` — see
     * {@see connectionPaneHtml()}.
     *
     * @param string $heading Translation key, passed through `Craft::t('harbour', ...)`.
     * @param string $valueHtml Already-safe HTML (encode plain text before passing it in).
     * @return string
     */
    private function connectionFieldHtml(string $heading, string $valueHtml): string {
        return Html::tag(
            'div',
            Html::tag('div', Html::encode(Craft::t('harbour', $heading)), ['class' => 'heading']) . Html::tag('div', $valueHtml, ['class' => 'input']),
            ['class' => 'field'],
        );
    }

    /**
     * @return string
     */
    private function testConnectionButtonHtml(): string {
        $this->registerTestConnectionJs();

        return Html::tag('button', Craft::t('harbour', 'Test'), [
            'type' => 'button',
            'class' => ['btn', 'small'],
            'data' => ['harbour-test-connection' => '1', 'element-id' => $this->id],
        ]);
    }

    /**
     * @return void
     */
    private function registerTestConnectionJs(): void {
        Craft::$app->getView()->registerJs(<<<JS
        (() => {
            if (window.harbourTestConnectionBound) return;
            window.harbourTestConnectionBound = true;

            // Shared by the "Test" button's click handler below and by
            // `registerAutoTestConnectionJs()`'s one-time auto-run, so
            // both paths show the same connection-failure detail the
            // same way.
            window.harbourTestConnection = (elementId, trigger) => {
                if (trigger) trigger.disabled = true;

                // The connection result (including the error detail on
                // an "unreachable" one) is shown as a session flash —
                // `MonitorsController::actionTestConnection()` sets it
                // server-side — rather than from this response directly,
                // so it's the reload below, not this ajax call, that
                // ends up displaying it: `notifications.twig` renders
                // whatever flash is pending on every CP page load.
                return Craft.sendActionRequest('POST', 'harbour/monitors/test-connection', {
                    data: { elementId },
                }).then(() => {
                    window.location.reload();
                }).catch((error) => {
                    Craft.cp.displayError(error?.response?.data?.message);
                    if (trigger) trigger.disabled = false;
                });
            };

            document.addEventListener('click', (event) => {
                const trigger = event.target.closest('[data-harbour-test-connection]');
                if (!trigger) return;

                event.preventDefault();
                window.harbourTestConnection(trigger.dataset.elementId, trigger);
            });
        })();
        JS, key: 'harbour-test-connection');
    }

    /**
     * @return void
     */
    private function registerAutoTestConnectionJs(): void {
        $this->registerTestConnectionJs();

        Craft::$app->getView()->registerJs(
            "window.harbourTestConnection(" . Json::encode((string) $this->id) . ");",
            key: "harbour-auto-test-connection-{$this->id}",
        );
    }

    /**
     * @param bool $isNew
     * @return bool
     */
    public function beforeSave(bool $isNew): bool {
        if ($this->_newApiKey !== null && $this->_newApiKey !== '') {
            $this->apiKey = base64_encode(Craft::$app->getSecurity()->encryptByKey($this->_newApiKey));
        }

        return parent::beforeSave($isNew);
    }

    /**
     * @param bool $isNew
     * @return void
     */
    public function afterSave(bool $isNew): void {
        if (!$this->propagating) {
            Db::upsert(Table::HARBOUR_MONITORS, [
                'id' => $this->id,
                'baseUrl' => $this->baseUrl,
                'apiKey' => $this->apiKey,
            ], [
                'baseUrl' => $this->baseUrl,
                'apiKey' => $this->apiKey,
            ]);

            // Same "never polled yet" gate `connectionPaneHtml()` uses for its
            // own one-time auto-poll — run it here too, synchronously, so a
            // monitor's real status (healthy/unreachable/incompatible) is
            // already on the row by the time this save redirects to the
            // element index (see `getPostEditUrl()`). Without this, a
            // brand-new monitor sits at the `lastStatus` property default
            // (`STATUS_UNREACHABLE`) until *something* polls it — the
            // connection pane's own poll only fires once someone opens this
            // monitor's edit screen, which the index redirect means might
            // never happen right after creating one. Still gated on
            // `getIsDraft()`/`baseUrl` the same way, so the blank unpublished
            // draft `elements/create` saves on its way to the edit screen
            // doesn't get polled with nothing to connect to yet.
            if (!$this->getIsDraft() && $this->baseUrl !== '' && $this->lastCheckedAt === null) {
                Harbour::getInstance()->getPolling()->poll($this);
            }
        }

        parent::afterSave($isNew);
    }
}
