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
 * Class m261126_035134_add_monitor_maintenance_tracking
 *
 * Adds the two columns `PollingService::poll()` needs to derive each
 * monitor's update urgency: `lastMaintainedAt` (stamped whenever a version
 * bump is detected between polls) and `needsAttention` (the tier computed
 * from that staleness plus whether any *critical* release is pending).
 * See `Monitor::ATTENTION_*`.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_035134_add_monitor_maintenance_tracking extends Migration {
    public function safeUp(): bool {
        $this->addColumn(Table::HARBOUR_MONITORS, 'lastMaintainedAt', $this->dateTime()->null());
        $this->addColumn(Table::HARBOUR_MONITORS, 'needsAttention', $this->string(20)->notNull()->defaultValue('none'));

        return true;
    }

    public function safeDown(): bool {
        $this->dropColumn(Table::HARBOUR_MONITORS, 'needsAttention');
        $this->dropColumn(Table::HARBOUR_MONITORS, 'lastMaintainedAt');

        return true;
    }
}
