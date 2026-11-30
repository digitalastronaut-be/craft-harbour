<?php

/**
 * Pure-unit test bootstrap: the Craft app is never booted here, so \Craft and \Yii --
 * both global classes outside the PSR-4 autoload map -- have to be pulled in by hand.
 * Craft::$app stays null for the whole suite; production code that guards on
 * `Craft::$app instanceof ...` before touching a service correctly skips those paths,
 * and Craft::t()/Yii::t() fall back to plain strtr() interpolation without translation.
 * Ported from core-seo-geo's own tests/Pest.php -- same house convention, see that
 * plugin's docblock for the fuller rationale.
 */
require_once dirname(__DIR__) . '/vendor/yiisoft/yii2/Yii.php';
require_once dirname(__DIR__) . '/vendor/craftcms/cms/src/Craft.php';

use digitalastronaut\craftharbour\elements\Monitor;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use JsonSchema\Validator;

/**
 * A plain `new Monitor()` fails here: `craft\base\Element`'s constructor
 * attaches `craft\behaviors\CustomFieldBehavior` through Yii's DI container,
 * which needs `Craft::$app` to resolve it -- null for this whole suite.
 * `newInstanceWithoutConstructor()` skips the constructor (and so `init()`)
 * entirely, which is fine for every test here: none of them touch custom
 * fields, and the plain-property/`getLastReport()`/`setLastReport()` reads
 * this suite does need don't go through any behavior.
 *
 * @return Monitor
 */
function newMonitor(): Monitor {
    return (new ReflectionClass(Monitor::class))->newInstanceWithoutConstructor();
}

/**
 * Root of the repo-level, versioned JSON contract both Bouy and Harbour's test
 * suites read from -- see `contracts/bouy-harbour/README.md`. Three levels up
 * from this file (tests/ -> harbour/ -> plugins/ -> repo root) rather than
 * anything resolved through either plugin's own path-repository install, so this
 * still works whether or not the root site's `composer install` has run.
 *
 * @return string
 */
function contractDir(): string {
    return dirname(__DIR__, 3) . '/contracts/bouy-harbour';
}

/**
 * Decodes `contracts/bouy-harbour/{$version}/{$name}.example.json` -- the one
 * literal payload both plugins' tests are written against, so a producer test
 * on Bouy's side and a consumer test here can't quietly drift apart.
 *
 * @param string $name e.g. `'status'`, `'response-times'`.
 * @param string $version Contract version directory, e.g. `'v1'`.
 * @return array
 */
function contractExample(string $name, string $version = 'v1'): array {
    return json_decode(contractExampleRaw($name, $version), true);
}

/**
 * The example fixture's exact bytes, undecoded -- what `mockGuzzleClient()`
 * should actually hand a service under test as a response body. Decoding it
 * (`contractExample()`) and re-encoding that PHP array back to JSON for the
 * mock response instead would round-trip every number through PHP's own
 * float/int rules (e.g. a literal `42.0` can come back as plain `42`),
 * risking a mismatch against `contractExample()`'s own decoded value that
 * has nothing to do with the service under test.
 *
 * @param string $name
 * @param string $version
 * @return string
 */
function contractExampleRaw(string $name, string $version = 'v1'): string {
    return (string) file_get_contents(contractDir() . "/{$version}/{$name}.example.json");
}

/**
 * Asserts `$data` validates against `contracts/bouy-harbour/{$version}/{$name}.schema.json`.
 * Mirrors Bouy's own `assertMatchesContractSchema()` -- used here to prove a
 * hand-edited fixture (e.g. "the same example, minus one optional key") still
 * describes a shape the schema itself considers valid, before feeding it to the
 * service under test as a degraded-payload case.
 *
 * @param mixed $data
 * @param string $name
 * @param string $version
 * @return void
 */
function assertMatchesContractSchema(mixed $data, string $name, string $version = 'v1'): void {
    $schemaPath = contractDir() . "/{$version}/{$name}.schema.json";
    $schema = json_decode((string) file_get_contents($schemaPath));
    $object = json_decode(json_encode($data));

    $validator = new Validator();
    $validator->validate($object, $schema);

    $errors = array_map(
        static fn(array $error): string => sprintf('[%s] %s', $error['property'], $error['message']),
        $validator->getErrors(),
    );

    expect($validator->isValid())->toBeTrue(implode("\n", $errors));
}

/**
 * A Guzzle client that never makes a real request -- every call returns the
 * next entry of `$responses` in order, each either a ready-made
 * `GuzzleHttp\Psr7\Response` (to simulate a non-2xx status or a particular
 * header) or a plain array/string body (wrapped here as a 200 JSON response,
 * the common case every consumer-contract test actually needs). Assigned to
 * `ResponseTimeService::$guzzleClient`/`RequestVolumeService::$guzzleClient`/
 * `PollingService::$guzzleClient` in place of the real `Craft::createGuzzleClient()`
 * those services otherwise fall back to -- see those properties' own docblocks.
 *
 * `$history`, when passed by reference, collects one `['request' =>
 * Psr7\Request, 'response' => ...]` entry per call in order -- the one way
 * to inspect what a service actually sent (query params, headers, body)
 * when the call site (`Craft::createGuzzleClient()->get(...)`) never hands
 * the request back to its own caller.
 *
 * @param array<int, array|string|Response|Throwable> $responses
 * @param array|null $history
 * @return Client
 */
function mockGuzzleClient(array $responses, ?array &$history = null): Client {
    $queue = array_map(
        static fn(mixed $response): Response|Throwable => match (true) {
            $response instanceof Response, $response instanceof Throwable => $response,
            is_string($response) => new Response(200, ['Content-Type' => 'application/json'], $response),
            default => new Response(200, ['Content-Type' => 'application/json'], json_encode($response)),
        },
        $responses,
    );

    $stack = HandlerStack::create(new MockHandler($queue));

    $history = [];
    $stack->push(Middleware::history($history));

    return new Client(['handler' => $stack]);
}
