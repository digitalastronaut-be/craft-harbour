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
 * Class m261126_170000_add_synthetic_checks
 *
 * Originally introduced `harbour_monitor_synthetic_checks` — one row per
 * poll attempt, carrying a curl-level DNS/TCP/TLS/TTFB/download timing
 * breakdown plus a classified failure stage/message. Dropped again two
 * migrations later (`m261126_190000_drop_synthetic_checks_table`): a
 * failed check only ever needed to *detect and classify* an outage, not
 * keep its own timing log — that detection now folds straight into
 * `Monitor::$lastIncidents` as a pseudo-incident (`PollingService::
 * upsertOutageIncident()`), the exact same reporting surface Bouy's real
 * incidents already use, timing legs and all dropped along with the
 * table since nothing ever read them back either.
 *
 * Created here by raw table name rather than a `Table::` constant, even
 * though one existed when this was first written — the constant was
 * removed in the same change that added the later drop migration, and a
 * `Table::` reference here would leave this migration unable to run
 * (undefined constant) on a fresh install replaying full history from
 * scratch.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class m261126_170000_add_synthetic_checks extends Migration {
    public function safeUp(): bool {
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

    public function safeDown(): bool {
        $this->dropAllForeignKeysToTable('{{%harbour_monitor_synthetic_checks}}');
        $this->dropTableIfExists('{{%harbour_monitor_synthetic_checks}}');

        return true;
    }
}
