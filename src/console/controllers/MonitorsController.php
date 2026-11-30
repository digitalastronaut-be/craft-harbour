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

namespace digitalastronaut\craftharbour\console\controllers;

use Craft;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\jobs\PollMonitorJob;

use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Class MonitorsController
 *
 * Intended to run on a cron, e.g. every 5 minutes:
 * `php craft harbour/monitors/poll`. No prune action here — Harbour
 * accumulates no history of its own to prune: response times and
 * completed outages are both read on demand from Bouy through a
 * short-TTL cache (`ResponseTimeService`/`DowntimeService`), and the one
 * *in-flight* outage a monitor can have is a small JSON snapshot on
 * `Monitor::$currentOutage` (`PollingService::trackCurrentOutage()`),
 * the same bounded-blob shape `lastReport`/`lastIncidents` already are.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorsController extends Controller {
    public $defaultAction = 'poll';

    /**
     * @return int
     */
    public function actionPoll(): int {
        $monitors = Monitor::find()->all();

        if (empty($monitors)) {
            $this->stdout("No enabled monitors\n");

            return ExitCode::OK;
        }

        foreach ($monitors as $monitor) {
            Craft::$app->getQueue()->push(new PollMonitorJob(['monitorId' => $monitor->id]));
        }

        Craft::$app->getQueue()->run();

        $this->stdout(sprintf("Polled %d monitor(s)\n", \count($monitors)));

        return ExitCode::OK;
    }
}
