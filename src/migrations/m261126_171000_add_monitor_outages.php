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
 * Class m261126_171000_add_monitor_outages
 *
 * Adds `harbour_monitors.consecutiveFailureCount` — reset to 0 on every
 * successful poll, incremented on every failed one (`PollingService::
 * poll()`) — and, originally, a dedicated `harbour_monitor_outages`
 * table. That table is dropped again two migrations later
 * (`m261126_180000_drop_monitor_outages_table`) in favor of reporting
 * outages through `Monitor::$lastIncidents`, the exact same channel
 * Bouy's real incidents already use — see that migration's own docblock.
 * `consecutiveFailureCount` survives that reversal; it's a plain column,
 * not a table, and still does the same debounce job.
 *
 * `harbour_monitor_outages` is created here by raw table name rather
 * than a `Table::` constant, even though one existed when this was
 * first written — the constant was removed in the same change that
 * added the later drop migration, and a `Table::` reference here would
 * leave this migration unable to run (undefined constant) on a fresh
 * install replaying full history from scratch.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_171000_add_monitor_outages extends Migration {
    public function safeUp(): bool {
        $this->addColumn(Table::HARBOUR_MONITORS, 'consecutiveFailureCount', $this->integer()->notNull()->defaultValue(0));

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

        // Lookup only, not a uniqueness constraint — "at most one open
        // outage per monitor" was enforced in `PollingService::poll()`
        // itself, not at the database level.
        $this->createIndex(null, '{{%harbour_monitor_outages}}', ['monitorId'], false);

        $this->addForeignKey(null, '{{%harbour_monitor_outages}}', 'monitorId', Table::HARBOUR_MONITORS, 'id', 'CASCADE', null);

        return true;
    }

    public function safeDown(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_outages}}');
        $this->dropTableIfExists('{{%harbour_monitor_outages}}');

        $this->dropColumn(Table::HARBOUR_MONITORS, 'consecutiveFailureCount');

        return true;
    }
}
