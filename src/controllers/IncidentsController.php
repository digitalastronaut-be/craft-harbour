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

namespace digitalastronaut\craftharbour\controllers;

use Craft;
use craft\helpers\App;
use craft\helpers\Json;
use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftharbour\elements\Monitor;
use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\jobs\PollMonitorJob;

use yii\web\UnauthorizedHttpException;

/**
 * Class IncidentsController
 *
 * Receives "a new incident exists" pings from Bouy-equipped sites.
 * Reachable at `actions/harbour/incidents/notify` — not a CP page, so
 * it's gated by the shared API key rather than a Craft user permission.
 *
 * Deliberately stores nothing itself: the ping carries no incident
 * detail (see Bouy's `NotifyNewIncidentJob`), it's purely a "go poll
 * now" trigger — pushes the same `PollMonitorJob` the routine cron does,
 * so an error doesn't just update the incidents list within seconds, it
 * refreshes the monitor's whole status/response-time picture too,
 * rather than leaving the rest of the dashboard to wait out the next
 * `harbour/monitors/poll` cron tick.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class IncidentsController extends Controller {
    protected array|int|bool $allowAnonymous = ['notify'];

    /**
     * @return Response
     * @throws UnauthorizedHttpException
     */
    public function actionNotify(): Response {
        $this->requirePostRequest();

        $configured = App::parseEnv(Harbour::getInstance()->getSettings()->apiKey);

        if ($configured === '' || !hash_equals($configured, $this->_bearerToken() ?? '')) {
            throw new UnauthorizedHttpException('Invalid or missing API key.');
        }

        $payload = Json::decode($this->request->getRawBody()) ?? [];
        $monitorUid = $payload['monitorUid'] ?? null;
        $monitor = $monitorUid ? Monitor::find()->uid($monitorUid)->status(null)->one() : null;

        if ($monitor === null) {
            Craft::warning(sprintf('Received a new-incident ping with no matching monitor (uid: %s)', $monitorUid ?: '(none)'), 'harbour');
        } else {
            Craft::$app->getQueue()->push(new PollMonitorJob(['monitorId' => $monitor->id]));
        }

        return $this->asRaw('')->setStatusCode(204);
    }

    /**
     * @return string|null
     */
    private function _bearerToken(): ?string {
        $header = $this->request->getHeaders()->get('Authorization');

        if ($header === null || !str_starts_with($header, 'Bearer ')) return null;

        return substr($header, 7);
    }
}
