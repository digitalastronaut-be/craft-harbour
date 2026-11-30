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
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\jobs\SendDailyDigestEmailJob;

use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Class DigestController
 *
 * Intended to run on a cron, once daily (e.g. `php craft harbour/digest/send`
 * early every morning) — separate from `MonitorsController::actionPoll()`'s
 * own, much more frequent, cron entry: that one keeps every monitor's
 * status fresh, this one just mails a summary of what it's already found.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class DigestController extends Controller {
    public $defaultAction = 'send';

    /**
     * @return int
     */
    public function actionSend(): int {
        $recipientEmails = Harbour::getInstance()->getSettings()->getDigestEmailAddresses();

        if (!$recipientEmails) {
            $this->stdout("No digest recipients configured\n");

            return ExitCode::OK;
        }

        if (!Monitor::find()->exists()) {
            $this->stdout("No monitors to report on\n");

            return ExitCode::OK;
        }

        Craft::$app->getQueue()->push(new SendDailyDigestEmailJob(['recipientEmails' => $recipientEmails]));
        Craft::$app->getQueue()->run();

        $this->stdout(sprintf("Sent the daily summary to %d recipient(s)\n", \count($recipientEmails)));

        return ExitCode::OK;
    }
}
