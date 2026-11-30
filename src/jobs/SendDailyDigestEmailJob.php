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
use craft\queue\QueueInterface;
use craft\web\View;

use digitalastronaut\craftharbour\Harbour;

use RuntimeException;

/**
 * Class SendDailyDigestEmailJob
 *
 * Pushed once a day by `console\controllers\DigestController::
 * actionSend()`, carrying only the recipient addresses — same reasoning
 * `qr-payments`' `SendPaymentsSummaryEmailJob` already documents for why
 * it's the addresses crossing the queue boundary rather than a settings
 * reference: the digest content is identical for everyone subscribed, so
 * `DigestService::build()` runs once here and the same rendered HTML is
 * mailed individually to each recipient.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class SendDailyDigestEmailJob extends BaseJob {
    /** @var string[] */
    public array $recipientEmails = [];

    /**
     * @param QueueInterface $queue
     * @return void
     */
    public function execute($queue): void {
        if (!$this->recipientEmails) return;

        $digest = Harbour::getInstance()->getDigest()->build();

        $html = Craft::$app->getView()->renderTemplate('harbour/emails/_dailyDigest', ['digest' => $digest], View::TEMPLATE_MODE_CP);

        $subject = Craft::t('harbour', 'Harbour daily summary — {date}', ['date' => $digest['date']->format('Y-m-d')]);

        foreach ($this->recipientEmails as $email) {
            $message = Craft::$app->getMailer()->compose()
                ->setTo($email)
                ->setSubject($subject)
                ->setHtmlBody($html);

            if (!$message->send()) {
                throw new RuntimeException("Mailer refused to send the Harbour daily digest to {$email}.");
            }
        }
    }

    /**
     * @inheritdoc
     */
    protected function defaultDescription(): ?string {
        return Craft::t('harbour', 'Sending daily summary email');
    }
}
