<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Security\BrowserPolicy;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * The path a real server receives after a redirect. RedirectAddressTest looks at the
 * address given to the HTTP client's handler; this one looks at what was sent.
 */
it('sends the path a redirect names, whichever way its accents are written', function (string $location, string $received): void {
    $sidecar = RedirectLoopback::start('127.0.0.1');

    try {
        $sidecar->answer([['match' => '/v1/', 'status' => 307, 'location' => $location]], '{"checkpoint":"cp_1"}');

        (new PlaywrightSidecarEngine(new Factory, new BrowserPolicy(['flabs.gen']), $sidecar->origin(), str_repeat('t', 32), 5))->checkpoint('att_1');

        $requests = $sidecar->requests();
        expect($requests)->toHaveCount(2)
            ->and($requests[0]['uri'])->toStartWith('/v1/')
            ->and($requests[1]['uri'])->toBe($received)
            ->and($requests[1]['method'])->toBe('POST');
    } finally {
        $sidecar->stop();
    }
})->with([
    'as UTF-8' => ["/\u{E9}t\u{E9}", '/%C3%A9t%C3%A9'],
    'percent-encoded' => ['/%C3%A9t%C3%A9', '/%C3%A9t%C3%A9'],
    'both' => ["/\u{E9}t%C3%A9?q=\u{E9}", '/%C3%A9t%C3%A9?q=%C3%A9'],
]);
