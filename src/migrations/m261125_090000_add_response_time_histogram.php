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
 * Class m261125_090000_add_response_time_histogram
 *
 * Mirrors Bouy's `m261125_090000_add_response_time_histogram` on
 * Harbour's own `harbour_monitor_response_time_buckets` table — one
 * integer column per bin in Bouy's `ResponseTimeService::BIN_EDGES_MS`,
 * so Harbour can render a response-time percentile chart from data it
 * already pulls via `PollingService::pollResponseTimes()`.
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
class m261125_090000_add_response_time_histogram extends Migration {
    /**
     * Bin count must match Bouy's `ResponseTimeService::BIN_EDGES_MS`
     * (8 edges -> 9 bins). Not imported directly since Harbour doesn't
     * depend on the Bouy package.
     */
    private const BIN_COUNT = 9;

    public function safeUp(): bool {
        for ($i = 0; $i < self::BIN_COUNT; $i++) {
            $this->addColumn('{{%harbour_monitor_response_time_buckets}}', "bin{$i}Count", $this->integer()->notNull()->defaultValue(0));
        }

        return true;
    }

    public function safeDown(): bool {
        for ($i = 0; $i < self::BIN_COUNT; $i++) {
            $this->dropColumn('{{%harbour_monitor_response_time_buckets}}', "bin{$i}Count");
        }

        return true;
    }
}
