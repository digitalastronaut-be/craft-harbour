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
 * Class m261124_170000_add_response_time_buckets
 *
 * Introduces `harbour_monitor_response_time_buckets`: the response-time
 * buckets `PollingService::pollResponseTimes()` pulls from each
 * monitor's `actions/bouy/response-times`, accumulated rather than just
 * snapshotted (unlike `lastReport`/`lastIncidents`) since the whole
 * point is a trend over time. This stays small for a different reason
 * than Bouy's own table does: it's bounded by *poll cadence* (one
 * upsert batch per monitor per cron tick), not by the monitored site's
 * traffic — the traffic-driven volume problem is already solved on
 * Bouy's side.
 *
 * Referenced here by raw table name rather than a `Table::` constant —
 * the constant was removed from `Table.php` once
 * `m261125_110000_drop_response_time_buckets` dropped this table, and a
 * `Table::` reference here would leave this migration unable to run
 * (undefined constant) on a fresh install replaying full history from
 * scratch.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261124_170000_add_response_time_buckets extends Migration {
    public function safeUp(): bool {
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

        $this->createIndex(null, '{{%harbour_monitor_response_time_buckets}}', ['monitorId', 'bucketStart'], true);

        $this->addForeignKey(null, '{{%harbour_monitor_response_time_buckets}}', 'monitorId', Table::HARBOUR_MONITORS, 'id', 'CASCADE', null);

        return true;
    }

    public function safeDown(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_response_time_buckets}}');
        $this->dropTableIfExists('{{%harbour_monitor_response_time_buckets}}');

        return true;
    }
}
