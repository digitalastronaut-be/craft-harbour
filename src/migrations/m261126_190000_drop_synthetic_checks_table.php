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
 * Class m261126_190000_drop_synthetic_checks_table
 *
 * Drops `harbour_monitor_synthetic_checks` — see
 * `m261126_170000_add_synthetic_checks`'s own (rewritten) docblock for
 * why: a failed synthetic poll only ever needed to detect and classify
 * an outage, which now reports straight into `Monitor::$lastIncidents`
 * as a pseudo-incident (`PollingService::upsertOutageIncident()`)
 * instead of its own table, timing legs included — nothing ever read
 * those back for display either.
 *
 * Referenced by raw table name rather than a `Table::` constant — once
 * a table is being removed, that constant goes with it (same precedent
 * as `m261125_110000_drop_response_time_buckets`/
 * `m261126_180000_drop_monitor_outages_table`). `safeDown()` only
 * recreates the empty schema; the historical per-poll timing data this
 * drops isn't coming back either way.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_190000_drop_synthetic_checks_table extends Migration {
    public function safeUp(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_synthetic_checks}}');
        $this->dropTableIfExists('{{%harbour_monitor_synthetic_checks}}');

        return true;
    }

    public function safeDown(): bool {
        $this->createTable('{{%harbour_monitor_synthetic_checks}}', [
            'id' => $this->primaryKey(),

            'monitorId' => $this->integer()->notNull(),
            'checkedAt' => $this->dateTime()->notNull(),
            'success' => $this->boolean()->notNull(),

            'dnsMs' => $this->integer()->null(),
            'tcpMs' => $this->integer()->null(),
            'tlsMs' => $this->integer()->null(),
            'ttfbMs' => $this->integer()->null(),
            'downloadMs' => $this->integer()->null(),
            'totalMs' => $this->integer()->null(),

            'httpStatus' => $this->integer()->null(),
            'failureStage' => $this->string(20)->null(),
            'failureMessage' => $this->string(500)->null(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, '{{%harbour_monitor_synthetic_checks}}', ['monitorId', 'checkedAt'], false);
        $this->addForeignKey(null, '{{%harbour_monitor_synthetic_checks}}', 'monitorId', '{{%harbour_monitors}}', 'id', 'CASCADE', null);

        return true;
    }
}
