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
 * Class m261124_120000_add_monitors
 *
 * Introduces `harbour_monitors` (the `Monitor` element's content table) and
 * `harbour_monitor_alerts` (a plain log table — not an element — of error
 * pings received from Bouy-equipped sites, see `AlertsController` and
 * `MonitorAlert`).
 *
 * `harbour_monitor_alerts` is referenced here by raw table name rather
 * than a `Table::` constant — the constant was removed from `Table.php`
 * once `m261124_160000_replace_alerts_with_incidents_cache` dropped the
 * table, and a `Table::` reference here would leave this migration
 * unable to run (undefined constant) on a fresh install replaying full
 * history from scratch.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261124_120000_add_monitors extends Migration {
    public function safeUp(): bool {
        $this->createTables();
        $this->createForeignKeys();
        $this->createIndexes();

        return true;
    }

    public function safeDown(): bool {
        $this->dropForeignKeys();
        $this->dropTableIfExists('{{%harbour_monitor_alerts}}');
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

            'uid' => $this->uid(),
        ]);

        $this->createTable('{{%harbour_monitor_alerts}}', [
            'id' => $this->primaryKey(),

            'monitorId' => $this->integer()->null(),
            'message' => $this->string(500)->notNull(),
            'url' => $this->string(255)->null(),
            'statusCode' => $this->integer()->notNull(),
            'occurredAt' => $this->dateTime()->notNull(),

            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);
    }

    /**
     * @return void
     */
    public function createForeignKeys(): void {
        $this->addForeignKey(null, Table::HARBOUR_MONITORS, 'id', Table::ELEMENTS, 'id', 'CASCADE', null);
        $this->addForeignKey(null, '{{%harbour_monitor_alerts}}', 'monitorId', Table::HARBOUR_MONITORS, 'id', 'SET NULL', null);
    }

    /**
     * @return void
     */
    public function createIndexes(): void {
        $this->createIndex(null, '{{%harbour_monitor_alerts}}', 'monitorId', false);
    }

    /**
     * @return void
     */
    public function dropForeignKeys(): void {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_alerts}}');
        $this->dropAllForeignKeysToTable(Table::HARBOUR_MONITORS);
    }
}
