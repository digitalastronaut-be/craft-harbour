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

namespace digitalastronaut\craftharbour\services;

use craft\base\Component;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Throwable;

/**
 * Class DiagnosticsService
 *
 * Classifies *why* a poll failed — DNS resolution, TCP connect, TLS
 * handshake, timeout, or an HTTP-level error response — from the curl
 * errno Guzzle's connect/request exceptions carry. A plain "couldn't
 * connect" message is nowhere near as actionable as "DNS resolution
 * failed" vs. "TLS certificate rejected" vs. "connection timed out",
 * the same distinction the CRM tool's own Guzzle-pool probing already
 * surfaces for the same class of problem.
 *
 * @author      Digitalastronaut
 * @package     Harbour
 * @since       v1.0.0-beta
 */
class DiagnosticsService extends Component {
    public const STAGE_DNS = 'dns';
    public const STAGE_TCP = 'tcp';
    public const STAGE_TLS = 'tls';
    public const STAGE_TIMEOUT = 'timeout';
    public const STAGE_HTTP = 'http';
    public const STAGE_UNKNOWN = 'unknown';

    /**
     * curl errno -> stage. Not exhaustive of every curl error, just the
     * ones that actually distinguish "where in the connection did this
     * fail" for a plain HTTPS GET — anything else falls back to
     * `STAGE_UNKNOWN` with curl's own message, rather than guessing.
     */
    private const CURL_ERRNO_STAGES = [
        6 => self::STAGE_DNS,        // CURLE_COULDNT_RESOLVE_HOST
        7 => self::STAGE_TCP,        // CURLE_COULDNT_CONNECT
        28 => self::STAGE_TIMEOUT,   // CURLE_OPERATION_TIMEDOUT
        35 => self::STAGE_TLS,       // CURLE_SSL_CONNECT_ERROR
        51 => self::STAGE_TLS,       // CURLE_PEER_FAILED_VERIFICATION
        60 => self::STAGE_TLS,       // CURLE_SSL_CACERT
    ];

    /**
     * Short, human label per stage — reused both for `classify()`'s own
     * message prefix and, as the pseudo-incident's `exceptionClass`, by
     * `PollingService`'s outage reporting (see that class's own
     * docblock on why an outage is merged into `Monitor::$lastIncidents`
     * rather than kept in a table of its own).
     */
    public const STAGE_LABELS = [
        self::STAGE_DNS => 'DNS resolution failed',
        self::STAGE_TCP => 'Connection refused',
        self::STAGE_TLS => 'TLS/SSL handshake failed',
        self::STAGE_TIMEOUT => 'Connection timed out',
        self::STAGE_HTTP => 'Unexpected HTTP response',
        self::STAGE_UNKNOWN => 'Request failed',
    ];

    /**
     * @param Throwable $exception As thrown by `Craft::createGuzzleClient()`'s request.
     * @return array{stage: string, message: string}
     */
    public function classify(Throwable $exception): array {
        $errno = $this->curlErrno($exception);

        if ($errno !== null && isset(self::CURL_ERRNO_STAGES[$errno])) {
            $stage = self::CURL_ERRNO_STAGES[$errno];

            return ['stage' => $stage, 'message' => self::STAGE_LABELS[$stage] . ': ' . $exception->getMessage()];
        }

        if ($exception instanceof RequestException && $exception->hasResponse()) {
            $status = $exception->getResponse()?->getStatusCode();

            return ['stage' => self::STAGE_HTTP, 'message' => self::STAGE_LABELS[self::STAGE_HTTP] . " (HTTP {$status})"];
        }

        return ['stage' => self::STAGE_UNKNOWN, 'message' => self::STAGE_LABELS[self::STAGE_UNKNOWN] . ': ' . $exception->getMessage()];
    }

    /**
     * Guzzle's curl handler attaches the raw `CURLE_*` code to
     * `ConnectException`/`RequestException`'s handler context under the
     * `errno` key — this is the only reliable, version-stable way to
     * get it (curl's own error *text* varies by libcurl version/locale,
     * the integer code doesn't).
     *
     * @param Throwable $exception
     * @return int|null
     */
    private function curlErrno(Throwable $exception): ?int {
        if (!$exception instanceof ConnectException && !$exception instanceof RequestException) return null;

        $context = $exception->getHandlerContext();

        return isset($context['errno']) ? (int) $context['errno'] : null;
    }
}
