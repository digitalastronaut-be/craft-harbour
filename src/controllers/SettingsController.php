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
use craft\base\PluginInterface;
use craft\web\Controller;
use craft\web\Response;

use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\PlatformVersionTracking;

/**
 * Class SettingsController
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class SettingsController extends Controller {
    public $defaultAction = 'index';
    protected array|int|bool $allowAnonymous = self::ALLOW_ANONYMOUS_NEVER;

    /**
     * @param PluginInterface|null $plugin
     * @return Response
     */
    public function actionIndex(?PluginInterface $plugin = null): Response {
        $this->requireAdmin(false);

        $plugin ??= Harbour::getInstance();

        return $this->renderTemplate('harbour/pages/_settings.twig', [
            'plugin' => $plugin,
            'settings' => $plugin->getSettings(),
            'platformVersionTrackingOptions' => PlatformVersionTracking::options(),
        ]);
    }

    /**
     * @return Response|null
     */
    public function actionSave(): ?Response {
        $this->requireAdmin(false);
        $this->requirePostRequest();

        $plugin = Harbour::getInstance();

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $this->request->getBodyParam('settings', []))) {
            $this->setFailFlash(Craft::t('harbour', 'Couldn’t save settings.'));

            Craft::$app->getUrlManager()->setRouteParams(['plugin' => $plugin]);

            return null;
        }

        $this->setSuccessFlash(Craft::t('harbour', 'Settings saved.'));

        return $this->redirectToPostedUrl();
    }
}
