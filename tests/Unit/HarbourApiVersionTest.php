<?php

use digitalastronaut\craftharbour\Harbour;

/**
 * Ties `Harbour::SUPPORTED_BOUY_API_VERSIONS` directly to the repo-level
 * contract fixture it's supposed to accept -- the same check
 * `contracts/bouy-harbour/contract-check.php` runs in CI, just also
 * exercised here on every `composer test` run inside this plugin.
 */
it('supports the newest contract version\'s own bouy.apiVersion example', function () {
    expect(Harbour::SUPPORTED_BOUY_API_VERSIONS)->toContain(contractExample('status')['bouy']['apiVersion']);
});
