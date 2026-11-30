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
 * Class m261124_160000_replace_alerts_with_incidents_cache
 *
 * Drops `harbour_monitor_alerts` (one row per error *occurrence* — the
 * table that grew unbounded with site traffic, not with distinct bugs)
 * in favor of `harbour_monitors.lastIncidents`, a bounded JSON snapshot
 * of whatever `actions/bouy/incidents` last returned — the same caching
 * shape `lastReport` already uses for version data. The real, grouped
 * incident data now lives only on Bouy (`bouy_incidents`).
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261124_160000_replace_alerts_with_incidents_cache extends Migration {
    public function safeUp(): bool {
        $this->addColumn(Table::HARBOUR_MONITORS, 'lastIncidents', $this->json()->null()->after('lastReport'));

        $this->dropAllForeignKeysToTable('{{%harbour_monitor_alerts}}');
        $this->dropTableIfExists('{{%harbour_monitor_alerts}}');

        return true;
    }

    public function safeDown(): bool {
        $this->dropColumn(Table::HARBOUR_MONITORS, 'lastIncidents');

        return true;
    }
}
