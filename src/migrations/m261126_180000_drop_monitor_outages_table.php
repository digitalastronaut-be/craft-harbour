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

/**
 * Class m261126_180000_drop_monitor_outages_table
 *
 * Drops `harbour_monitor_outages`, introduced by `m261126_171000_add_monitor_outages`
 * — outages don't get a table of their own after all: they're reported
 * through the exact same channel as Bouy's own incidents,
 * `Monitor::$lastIncidents` (see `PollingService::upsertOutageIncident()`/
 * `resolveOutageIncident()`), under a fixed `connectivity` fingerprint so
 * there's at most one per monitor, same as this table enforced at the
 * application level. `consecutiveFailureCount` (added by that same
 * migration) stays — it's a plain column on `harbour_monitors`, not a
 * table of its own, and still does the same debounce job.
 *
 * Referenced by raw table name rather than a `Table::` constant — once a
 * table is being removed, that constant goes with it (same precedent as
 * `m261125_110000_drop_response_time_buckets`). `safeDown()` only
 * recreates the empty schema, also matching that migration's precedent.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_180000_drop_monitor_outages_table extends Migration {
    public function safeUp(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_outages}}');
        $this->dropTableIfExists('{{%harbour_monitor_outages}}');

        return true;
    }

    public function safeDown(): bool {
        $this->createTable('{{%harbour_monitor_outages}}', [
            'id' => $this->primaryKey(),

            'monitorId' => $this->integer()->notNull(),
            'failureStage' => $this->string(20)->notNull(),
            'message' => $this->string(500)->null(),
            'firstFailedAt' => $this->dateTime()->notNull(),
            'lastFailedAt' => $this->dateTime()->notNull(),
            'resolvedAt' => $this->dateTime()->null(),
            'occurrenceCount' => $this->integer()->notNull()->defaultValue(1),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, '{{%harbour_monitor_outages}}', ['monitorId'], false);
        $this->addForeignKey(null, '{{%harbour_monitor_outages}}', 'monitorId', '{{%harbour_monitors}}', 'id', 'CASCADE', null);

        return true;
    }
}
