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

namespace digitalastronaut\craftharbour\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldLayoutElement;
use craft\helpers\Cp;

use digitalastronaut\craftharbour\elements\Monitor;

use yii\base\NotSupportedException;

/**
 * Class MonitorFieldsField
 *
 * Renders `Monitor`'s user-entered native attributes — the Bouy base URL
 * and API key — plus a read-only "Monitor ID" field (this `Monitor`'s own
 * element `uid`), which the admin copies into that site's Bouy
 * `monitorUid` setting to pair the two up for alert delivery.
 *
 * The API key field is always posted blank and never echoes the decrypted
 * value back into the page — see `Monitor::setApiKey()` for why a blank
 * submission means "leave it unchanged" rather than "clear it".
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class MonitorFieldsField extends FieldLayoutElement {
    /**
     * @return string
     * @throws NotSupportedException always, this element isn't user-configurable.
     */
    public function selectorHtml(): string {
        throw new NotSupportedException(sprintf('%s should not be included in user-modifiable field layouts.', self::class));
    }

    /**
     * @param ElementInterface|null $element
     * @param bool $static
     * @return string|null
     */
    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string {
        if (!$element instanceof Monitor) return null;

        return $this->baseUrlFieldHtml($element, $static)
            . $this->apiKeyFieldHtml($element, $static)
            . $this->uidFieldHtml($element);
    }

    /**
     * @param Monitor $element
     * @param bool $static
     * @return string
     */
    private function baseUrlFieldHtml(Monitor $element, bool $static): string {
        return Cp::textFieldHtml([
            'label' => Craft::t('harbour', 'Base URL'),
            'instructions' => Craft::t('harbour', 'The site’s base URL, e.g. `https://client-site.com`. Bouy’s status endpoint is pulled from `{baseUrl}/actions/bouy/status`.'),
            'id' => 'baseUrl',
            'name' => 'baseUrl',
            'type' => 'url',
            'value' => $element->baseUrl,
            'required' => true,
            'disabled' => $static,
            'errors' => $element->getErrors('baseUrl'),
        ]);
    }

    /**
     * @param Monitor $element
     * @param bool $static
     * @return string
     */
    private function apiKeyFieldHtml(Monitor $element, bool $static): string {
        $hasExistingKey = $element->apiKey !== '';

        return Cp::textFieldHtml([
            'label' => Craft::t('harbour', 'API key'),
            'instructions' => $hasExistingKey
                ? Craft::t('harbour', 'The site’s Bouy API key. Leave blank to keep the current key.')
                : Craft::t('harbour', 'The site’s Bouy API key.'),
            'id' => 'newApiKey',
            'name' => 'newApiKey',
            'type' => 'password',
            'placeholder' => $hasExistingKey ? Craft::t('harbour', '•••• (unchanged)') : null,
            'value' => '',
            'required' => !$hasExistingKey,
            'disabled' => $static,
            'errors' => $element->getErrors('newApiKey'),
        ]);
    }

    /**
     * @param Monitor $element
     * @return string
     */
    private function uidFieldHtml(Monitor $element): string {
        if (!$element->id) return '';

        return Cp::textFieldHtml([
            'label' => Craft::t('harbour', 'Monitor ID'),
            'instructions' => Craft::t('harbour', 'Paste this into the site’s Bouy settings (“Monitor ID”) so its error pings are linked back to this monitor.'),
            'id' => 'monitorUid',
            'value' => $element->uid,
            'readonly' => true,
            'disabled' => true,
        ]);
    }

    /**
     * @inheritdoc
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array {
        return [];
    }
}
