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

namespace digitalastronaut\craftharbour\models;

use Craft;
use craft\base\Model;
use craft\behaviors\EnvAttributeParserBehavior;

use digitalastronaut\craftharbour\helpers\PlatformVersionTracking;

/**
 * Class Settings
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class Settings extends Model {
    public string $pluginName = 'Harbour';

    /**
     * Shared secret every Bouy-equipped site must send as
     * `Authorization: Bearer <apiKey>` when pinging this installation about
     * an error. One key for every site for now — Harbour has no per-site
     * records yet. Supports an environment variable reference via
     * `App::parseEnv()`.
     */
    public string $apiKey = '';

    /**
     * How long a monitor can go without a detected version bump, while a
     * non-critical update is pending, before `PollingService::
     * computeNeedsAttention()` flags it `Monitor::ATTENTION_ELEVATED`. A
     * pending *critical* release is always urgent regardless of this
     * setting.
     */
    public int $staleMaintenanceDays = 30;

    /**
     * `editableTableField` rows (`{email: string}`, see `_settings.twig`)
     * — every address here receives `jobs\SendDailyDigestEmailJob`'s
     * daily summary, queued once a day by `console\controllers\
     * DigestController::actionSend()`. Empty means the digest is never
     * queued, same "nobody configured, nothing happens" precedent
     * `IncidentsController::actionNotify()`'s own `apiKey` check already
     * sets for a Harbour install with nothing set up yet.
     *
     * @var array `editableTableField` rows, each `{email: string}`.
     */
    public array $digestRecipientEmails = [];

    /**
     * How urgently `MonitorsController::actionPlatform()`'s "Platform"
     * table badge should treat a PHP update that isn't on the
     * currently-installed release line — see `PlatformVersionTracking`.
     * Defaults to `PATCH`: most hosts constrain PHP independently of
     * Craft/plugin updates and lag a full minor/major line behind, often
     * for a long time, so following the latest *line* by default would
     * just nag about an update nobody monitored here can actually
     * perform. A critical vulnerability against the installed version is
     * unaffected either way — see `PollingService::computeNeedsAttention()`.
     */
    public string $phpVersionTracking = PlatformVersionTracking::PATCH;

    /**
     * Same as {@see $phpVersionTracking}, for whichever database engine
     * a monitor's site actually runs (MySQL, MariaDB, or PostgreSQL —
     * see Bouy's `PlatformService::PRODUCTS`). Named after the common
     * case rather than `databaseVersionTracking`, but governs all three
     * engines: a monitored site only ever runs one.
     */
    public string $mysqlVersionTracking = PlatformVersionTracking::PATCH;

    /**
     * @return array
     */
    public function behaviors(): array {
        return array_merge(parent::behaviors(), [
            'parser' => [
                'class' => EnvAttributeParserBehavior::class,
                'attributes' => ['apiKey'],
            ],
        ]);
    }

    /**
     * @return array
     */
    protected function defineRules(): array {
        return array_merge(parent::defineRules(), [
            [['pluginName', 'apiKey'], 'string'],
            [['apiKey'], 'required'],
            [['staleMaintenanceDays'], 'integer', 'min' => 1],
            [['phpVersionTracking', 'mysqlVersionTracking'], 'in', 'range' => PlatformVersionTracking::handles()],
            [['digestRecipientEmails'], 'validateDigestRecipientEmails'],
        ]);
    }

    /**
     * @param string $attribute
     * @return void
     */
    public function validateDigestRecipientEmails(string $attribute): void {
        foreach ($this->$attribute as $row) {
            $email = trim($row['email'] ?? '');

            if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) !== false) continue;

            $this->addError($attribute, Craft::t('harbour', '“{email}” isn’t a valid email address.', ['email' => $email]));
        }
    }

    /**
     * Flattened, deduplicated counterpart of {@see $digestRecipientEmails}
     * — what `console\controllers\DigestController::actionSend()` and
     * the digest email settings field actually want, rather than every
     * caller re-plucking `email` off each row itself.
     *
     * @return string[]
     */
    public function getDigestEmailAddresses(): array {
        $emails = array_map(static fn(array $row): string => trim($row['email'] ?? ''), $this->digestRecipientEmails);

        return array_values(array_unique(array_filter($emails, static fn(string $email): bool => $email !== '')));
    }
}
