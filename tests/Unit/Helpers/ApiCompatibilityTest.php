<?php

use digitalastronaut\craftharbour\Harbour;
use digitalastronaut\craftharbour\helpers\ApiCompatibility;

it('supports every version listed in Harbour::SUPPORTED_BOUY_API_VERSIONS', function () {
    foreach (Harbour::SUPPORTED_BOUY_API_VERSIONS as $version) {
        expect(ApiCompatibility::isSupported($version))->toBeTrue();
    }
});

it('rejects a version not in the supported list', function () {
    $unsupported = '999.0.0';

    expect(Harbour::SUPPORTED_BOUY_API_VERSIONS)->not->toContain($unsupported);
    expect(ApiCompatibility::isSupported($unsupported))->toBeFalse();
});

it('treats a missing apiVersion (a pre-versioning Bouy) as unsupported, never as implicitly compatible', function () {
    expect(ApiCompatibility::isSupported(null))->toBeFalse();
});

it('names both the reported and supported versions in the incompatible message', function () {
    $message = ApiCompatibility::incompatibleMessage('99.0.0');

    expect($message)->toContain('99.0.0');
    foreach (Harbour::SUPPORTED_BOUY_API_VERSIONS as $version) {
        expect($message)->toContain((string) $version);
    }
});

it('explains a missing apiVersion as a pre-versioning Bouy rather than printing a blank version', function () {
    expect(ApiCompatibility::incompatibleMessage(null))->toContain('pre-versioning');
});
