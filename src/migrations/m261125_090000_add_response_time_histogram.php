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
 * Class m261125_090000_add_response_time_histogram
 *
 * Mirrors Bouy's `m261125_090000_add_response_time_histogram` on
 * Harbour's own `harbour_monitor_response_time_buckets` table — one
 * integer column per bin in Bouy's `ResponseTimeService::BIN_EDGES_MS`,
 * so Harbour can render a response-time percentile chart from data it
 * already pulls via `PollingService::pollResponseTimes()`.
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
            $this->addColumn(Table::HARBOUR_MONITOR_RESPONSE_TIME_BUCKETS, "bin{$i}Count", $this->integer()->notNull()->defaultValue(0));
        }

        return true;
    }

    public function safeDown(): bool {
        for ($i = 0; $i < self::BIN_COUNT; $i++) {
            $this->dropColumn(Table::HARBOUR_MONITOR_RESPONSE_TIME_BUCKETS, "bin{$i}Count");
        }

        return true;
    }
}
