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
 * Class m261126_200000_add_current_outage_tracking
 *
 * Adds `harbour_monitors.currentOutage` — `null` while a monitor is
 * healthy, else a small JSON blob (`{startedAt, initialStage,
 * initialHttpStatus, lastStage, lastHttpStatus, lastMessage}`) tracking
 * the *in-flight* outage `PollingService::poll()` is watching. The same
 * kind of "current snapshot" blob `lastReport`/`lastIncidents` already
 * are, just for connectivity instead of version/error data — and like
 * those two, read lazily (`Monitor::getCurrentOutage()`, mirroring
 * `getLastReport()`) rather than eagerly selected in `MonitorQuery`.
 *
 * This is deliberately Harbour-local and transient: the *permanent*
 * record of a completed outage lives on Bouy's own `bouy_downtime`
 * table (see that migration's docblock) — this column only ever holds
 * the one outage that hasn't finished yet, cleared the moment it's
 * reported there.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_200000_add_current_outage_tracking extends Migration {
    public function safeUp(): bool {
        $this->addColumn(Table::HARBOUR_MONITORS, 'currentOutage', $this->json()->null());

        return true;
    }

    public function safeDown(): bool {
        $this->dropColumn(Table::HARBOUR_MONITORS, 'currentOutage');

        return true;
    }
}
