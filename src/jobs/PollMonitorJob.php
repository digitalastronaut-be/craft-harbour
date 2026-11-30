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

namespace digitalastronaut\craftharbour\jobs;

use Craft;
use craft\queue\BaseJob;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;

/**
 * Class PollMonitorJob
 *
 * Polls one monitor via `PollingService`. Pushed once per enabled monitor
 * by `console\controllers\MonitorsController::actionPoll()` — one job per
 * site keeps a single slow/unreachable site from delaying every other
 * poll, same reasoning `qr-payments`' reminder cron pushes one job per
 * payment type rather than looping inline. Also pushed, out of band from
 * that routine cron, by `IncidentsController::actionNotify()` the moment
 * Bouy pings that a new incident exists — so an error doesn't just
 * refresh the incidents list within seconds, it refreshes the whole
 * monitor (status, response time, incidents all together) rather than
 * leaving the rest to wait out the next cron tick.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class PollMonitorJob extends BaseJob {
    public int $monitorId;

    /**
     * @inheritdoc
     */
    public function execute($queue): void {
        $monitor = Monitor::find()->id($this->monitorId)->status(null)->one();

        if ($monitor === null) return;

        Harbour::getInstance()->getPolling()->poll($monitor);
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string {
        return Craft::t('harbour', 'Polling monitor');
    }
}
