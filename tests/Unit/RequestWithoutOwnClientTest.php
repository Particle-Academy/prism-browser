<?php

declare(strict_types=1);

use Illuminate\Http\Client\Factory;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;

/**
 * What the application's fake and middleware see of the requests that $send makes.
 *
 * @param  Closure(Factory): mixed  $send
 * @return array{fake: int, middleware: int, sent: int, options: array<string, mixed>, headers: array<string, mixed>, redirects: mixed}
 */
function seenByTheApplication(Closure $send): array
{
    $seen = ['fake' => 0, 'middleware' => 0, 'sent' => 0, 'options' => [], 'headers' => [], 'redirects' => null];
    $http = new Factory;
    $http->preventStrayRequests();
    $http->globalOptions(['connect_timeout' => 3]);
    $http->globalMiddleware(function (callable $handler) use (&$seen): Closure {
        return function ($request, array $options) use ($handler, &$seen) {
            $seen['middleware']++;

            return $handler($request, $options);
        };
    });
    $http->fake(function ($request, array $options) use (&$seen, $http) {
        $seen['fake']++;
        $seen['headers'] = $request->headers();
        $seen['redirects'] = $options['allow_redirects'] ?? null;
        unset($options['allow_redirects']);
        ksort($options);
        $seen['options'] = array_map(fn (mixed $value): mixed => is_object($value) ? $value::class : $value, $options);

        return $http->response(['checkpoint' => 'cp_1']);
    });

    try {
        $send($http);
    } catch (BrowserRefused $refused) {
        // Capture refuses an answer that is not a picture.
        expect($refused->code())->toBe('malformed_sidecar_response');
    }
    $seen['sent'] = count($http->recorded());

    return $seen;
}

it('sends one request with the same options as any other when the application gives no client of its own', function (string $entry): void {
    $token = str_repeat('t', 32);
    $ours = seenByTheApplication(fn (Factory $http) => $entry === 'engine'
        ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), 'http://127.0.0.1:4319', $token, 5))->checkpoint('att_1')
        : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), 'http://127.0.0.1:4319', $token))->capture('https://flabs.gen/', new CaptureRequest([375])));
    $other = seenByTheApplication(fn (Factory $http) => $http->baseUrl('http://127.0.0.1:4319')->withToken($token)->acceptJson()->timeout($ours['options']['timeout'])
        ->post('/v1/any', $ours['options']['laravel_data']));

    expect([$ours['fake'], $ours['middleware'], $ours['sent']])->toBe([1, 1, 1])
        ->and([$other['fake'], $other['middleware'], $other['sent']])->toBe([1, 1, 1])
        ->and($ours['options'])->toEqual($other['options'])
        ->and($ours['headers'])->toEqual($other['headers'])
        ->and($ours['headers']['Authorization'])->toBe(['Bearer '.$token])
        ->and($ours['options'])->toHaveKeys(['connect_timeout', 'laravel_data', 'timeout'])
        ->and($ours['options']['connect_timeout'])->toBe(3);
})->with(['engine', 'capture']);
