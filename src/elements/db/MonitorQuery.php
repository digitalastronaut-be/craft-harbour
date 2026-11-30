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

namespace digitalastronaut\craftharbour\elements\db;

use Craft;
use craft\elements\db\ElementQuery;

use digitalastronaut\craftharbour\elements\Monitor;

use yii\db\Expression;

/**
 * Class MonitorQuery
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorQuery extends ElementQuery {
    /**
     * Filters by `Monitor::$needsAttention` — e.g. `['needsAttention' =>
     * Monitor::ATTENTION_CRITICAL]` in a `defineSources()` source's
     * `criteria`.
     */
    public ?string $needsAttention = null;

    /**
     * @return bool
     */
    protected function beforePrepare(): bool {
        $this->joinElementTable('harbour_monitors');

        // `lastReport`/`lastIncidents` are deliberately left out here — they're
        // JSON blobs that can run into the hundreds of KB each, and Craft's
        // element queries re-sort the full joined row set *after* the
        // id-only subquery's own `LIMIT`, carrying every selected column
        // (these two included) through the sort buffer for every row in the
        // result. With even a handful of monitors that's enough combined
        // blob data to exceed MySQL's default `sort_buffer_size`, failing
        // the whole query with "Out of sort memory". `Monitor::getLastReport()`/
        // `getLastIncidents()` lazy-load these individually instead — one
        // small single-row query per monitor that actually needs one,
        // rather than every row in every listing carrying both always.
        $this->query->addSelect([
            'harbour_monitors.baseUrl',
            'harbour_monitors.apiKey',
            'harbour_monitors.lastStatus',
            'harbour_monitors.lastCheckedAt',
            'harbour_monitors.lastResponseTimeMs',
            'harbour_monitors.lastError',
            'harbour_monitors.lastMaintainedAt',
            'harbour_monitors.needsAttention',
            'harbour_monitors.consecutiveFailureCount',
        ]);

        if ($this->needsAttention !== null) {
            $this->subQuery->andWhere(['harbour_monitors.needsAttention' => $this->needsAttention]);
        }

        return parent::beforePrepare();
    }

    /**
     * Reconstructs `Monitor::getStatus()`'s own precedence: the two
     * health statuses only ever apply to an *enabled* monitor (a disabled
     * one reports `STATUS_DISABLED` regardless of its last known health),
     * so filtering by one of them has to require `elements.enabled` too —
     * same reasoning as `PaymentQuery::statusCondition()`'s own
     * effective-status reconstruction.
     *
     * @param string $status
     * @return mixed
     */
    protected function statusCondition(string $status): mixed {
        return match ($status) {
            Monitor::STATUS_HEALTHY, Monitor::STATUS_UNREACHABLE => [
                'and',
                ['elements.enabled' => true],
                ['harbour_monitors.lastStatus' => $status],
            ],
            default => parent::statusCondition($status),
        };
    }

    /**
     * Returns the number of matching monitors per `lastStatus`, counted at
     * the database level — used by `Monitor::defineSources()` to badge
     * each status source without a PHP loop. A disabled monitor is counted
     * under its own `lastStatus`, same as `statusCondition()` leaves
     * `Element::STATUS_DISABLED` to the base class rather than reconstructing
     * it here — `defineSources()` only ever asks for the two health
     * statuses, same split `Monitor::statuses()` makes.
     *
     * @return array<string, int> `lastStatus` handle => count
     */
    public function statusCounts(): array {
        $db = Craft::$app->getDb();

        $query = clone $this;
        $query->orderBy(null);
        $query->prepare($db->getQueryBuilder());

        $rows = (clone $query->subQuery)
            ->select(['status' => 'harbour_monitors.lastStatus', 'count' => new Expression('COUNT(*)')])
            ->groupBy(['harbour_monitors.lastStatus'])
            ->all();

        return array_map('intval', array_column($rows, 'count', 'status'));
    }

    /**
     * Same shape as {@see statusCounts()}, grouped by `needsAttention`
     * instead — used by `Monitor::defineSources()` to badge the "Needs
     * attention" sources.
     *
     * @return array<string, int> `needsAttention` handle => count
     */
    public function needsAttentionCounts(): array {
        $db = Craft::$app->getDb();

        $query = clone $this;
        $query->needsAttention = null;
        $query->orderBy(null);
        $query->prepare($db->getQueryBuilder());

        $rows = (clone $query->subQuery)
            ->select(['attention' => 'harbour_monitors.needsAttention', 'count' => new Expression('COUNT(*)')])
            ->groupBy(['harbour_monitors.needsAttention'])
            ->all();

        return array_map('intval', array_column($rows, 'count', 'attention'));
    }
}
