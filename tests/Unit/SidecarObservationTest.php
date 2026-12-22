<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Prism\Browser\Data\Observation;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;

/** What the engine makes of one answer of the sidecar, given as its JSON text. */
function observationFrom(string $json): Observation
{
    $http = new Factory;
    $http->fake(['*' => $http->response($json, 200, ['Content-Type' => 'application/json'])]);

    return (new PlaywrightSidecarEngine($http, new BrowserPolicy(['example.com']), 'http://127.0.0.1:4319', str_repeat('t', 32)))->observe('att_1');
}

function sidecarAnswer(mixed $id, string $title = 'Example'): string
{
    return json_encode(['observation_id' => $id, 'url' => 'https://example.com/', 'origin' => 'https://example.com', 'title' => $title, 'elements' => [], 'visible_text' => []], JSON_THROW_ON_ERROR);
}

it('accepts an observation id of letters, digits, underscores and hyphens', function (string $id): void {
    expect(observationFrom(sidecarAnswer($id))->id)->toBe($id);
})->with(['obs_1', 'obs_0b1f3c58-9f0e-4a53-8f0e-2f8d5f1c7a10', 'A', str_repeat('a', 64)]);

it('refuses any other observation id', function (mixed $id): void {
    try {
        observationFrom(sidecarAnswer($id));
        throw new LogicException('expected a refusal');
    } catch (BrowserRefused $refused) {
        expect($refused->code())->toBe('malformed_sidecar_response');
    }
})->with([
    'empty' => [''],
    'words' => ['words of the page'],
    'too long' => [str_repeat('a', 65)],
    'a line feed at the end' => ["obs_1\n"],
    'markup' => ['<b>'],
    'a letter outside ASCII' => ['оbs_1'],
    'a number' => [1],
    'null' => [null],
]);

it('refuses an answer with half of a surrogate pair', function (string $half): void {
    try {
        observationFrom(str_replace('HALF', $half, sidecarAnswer('obs_1', 'HALF')));
        throw new LogicException('expected a refusal');
    } catch (BrowserRefused $refused) {
        expect($refused->code())->toBe('malformed_sidecar_response');
    }
})->with(['\ud800<', '\udc00<']);
