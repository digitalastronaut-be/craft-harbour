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

namespace digitalastronaut\craftharbour\migrations;

use craft\db\Migration;

use digitalastronaut\craftharbour\helpers\Table;

/**
 * Class m261125_110000_drop_response_time_buckets
 *
 * Drops `harbour_monitor_response_time_buckets` — the same unbounded-growth
 * shape `m261124_160000_replace_alerts_with_incidents_cache` already
 * removed for incidents ("the table that grew unbounded with site
 * traffic... the real, grouped incident data now lives only on Bouy"), just
 * reintroduced here per-monitor with no rollup or pruning of its own.
 * Response times now live only on Bouy too: Harbour fetches them on demand
 * from Bouy's range-query endpoint (`ResponseTimeService::getReportForRange()`)
 * through a short-TTL cache rather than accumulating a second copy.
 *
 * Referenced by raw table name rather than a `Table::` constant — once a
 * table is being removed, that constant goes with it (same precedent as
 * the alerts-cache migration referencing `'{{%harbour_monitor_alerts}}'`
 * directly). `safeDown()` only recreates the empty schema, also matching
 * that migration's precedent — the historical data this drops isn't
 * coming back either way.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261125_110000_drop_response_time_buckets extends Migration {
    public function safeUp(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_response_time_buckets}}');
        $this->dropTableIfExists('{{%harbour_monitor_response_time_buckets}}');

        return true;
    }

    public function safeDown(): bool {
        $this->createTable('{{%harbour_monitor_response_time_buckets}}', [
            'id' => $this->primaryKey(),

            'monitorId' => $this->integer()->notNull(),
            'bucketStart' => $this->dateTime()->notNull(),
            'sampleCount' => $this->integer()->notNull()->defaultValue(0),
            'avgMs' => $this->integer()->notNull(),
            'minMs' => $this->integer()->notNull(),
            'maxMs' => $this->integer()->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        for ($i = 0; $i < 9; $i++) {
            $this->addColumn('{{%harbour_monitor_response_time_buckets}}', "bin{$i}Count", $this->integer()->notNull()->defaultValue(0));
        }

        $this->createIndex(null, '{{%harbour_monitor_response_time_buckets}}', ['monitorId', 'bucketStart'], true);

        $this->addForeignKey(null, '{{%harbour_monitor_response_time_buckets}}', 'monitorId', Table::HARBOUR_MONITORS, 'id', 'CASCADE', null);

        return true;
    }
}
