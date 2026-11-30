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
 * Class Install
 *
 * Creates the schema a fresh install should end up with — the net result
 * of every chronological migration in this folder, not just the first one.
 * `craft\base\Plugin::install()` runs this, then marks all of those
 * chronological migrations as already applied without actually running
 * them, so this has to reflect their combined effect or a fresh install
 * silently ends up missing tables/columns the chronological migrations
 * would otherwise have added.
 *
 * Several tables introduced along the way — `harbour_monitor_alerts`
 * (`m261124_120000_add_monitors`), `harbour_monitor_response_time_buckets`
 * (`m261124_170000_add_response_time_buckets`), `harbour_monitor_synthetic_checks`
 * (`m261126_170000_add_synthetic_checks`) and `harbour_monitor_outages`
 * (`m261126_171000_add_monitor_outages`) — are dropped again by a later
 * migration and so don't appear here; only `harbour_monitors` survives to
 * the current schema.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class Install extends Migration {
    public function safeUp(): bool {
        $this->createTables();
        $this->createForeignKeys();

        return true;
    }

    public function safeDown(): bool {
        $this->dropForeignKeys();
        $this->dropTableIfExists(Table::HARBOUR_MONITORS);

        return true;
    }

    /**
     * @return void
     */
    public function createTables(): void {
        $this->createTable(Table::HARBOUR_MONITORS, [
            'id' => $this->primaryKey(),

            'baseUrl' => $this->string(255)->notNull(),
            'apiKey' => $this->text()->notNull(),

            'lastStatus' => $this->string(20)->notNull()->defaultValue('unreachable'),
            'lastCheckedAt' => $this->dateTime()->null(),
            'lastResponseTimeMs' => $this->integer()->null(),
            'lastError' => $this->string(500)->null(),
            'lastReport' => $this->json()->null(),
            'lastIncidents' => $this->json()->null(),

            'uid' => $this->uid(),

            'lastMaintainedAt' => $this->dateTime()->null(),
            'needsAttention' => $this->string(20)->notNull()->defaultValue('none'),
            'consecutiveFailureCount' => $this->integer()->notNull()->defaultValue(0),
            'currentOutage' => $this->json()->null(),
        ]);
    }

    /**
     * @return void
     */
    public function createForeignKeys(): void {
        $this->addForeignKey(null, Table::HARBOUR_MONITORS, 'id', Table::ELEMENTS, 'id', 'CASCADE', null);
    }

    /**
     * @return void
     */
    public function dropForeignKeys(): void {
        $this->dropAllForeignKeysToTable(Table::HARBOUR_MONITORS);
    }
}
