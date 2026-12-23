<?php

declare(strict_types=1);

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;

/*
 * PHP can keep the arguments of every call in an exception, and an error report may show them. The sidecar token is in
 * a header of the request, so it must not be in the ones a failed request leaves behind.
 */

const TRACED_TOKEN = 'fake-sidecar-token-0000000000000000000001';

/** @return list<string> where the token stands in the text or array arguments of any frame, earlier exceptions included */
function framesWithTheToken(?Throwable $failure): array
{
    $found = [];
    $look = function (mixed $value, string $at) use (&$look, &$found): void {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $look($item, $at.'.'.$key);
            }
        } elseif (is_string($value) && str_contains($value, TRACED_TOKEN)) {
            $found[] = $at;
        }
    };
    for (; $failure !== null; $failure = $failure->getPrevious()) {
        foreach ($failure->getTrace() as $frame) {
            foreach ($frame['args'] ?? [] as $position => $argument) {
                $look($argument, $frame['function'].'#'.$position);
            }
        }
    }

    return $found;
}

beforeEach(function (): void {
    $this->ignoreArguments = ini_set('zend.exception_ignore_args', '0');
});

afterEach(function (): void {
    ini_set('zend.exception_ignore_args', (string) $this->ignoreArguments);
});

it('keeps the token out of the arguments of a failed request', function (string $entry, Closure $answer, string $code): void {
    $http = new Factory;
    $http->preventStrayRequests();
    $http->fake($answer);
    $failure = null;

    try {
        $entry === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), 'http://127.0.0.1:4319', TRACED_TOKEN, 5))->checkpoint('att_1')
            : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), 'http://127.0.0.1:4319', TRACED_TOKEN))->capture('https://flabs.gen/', new CaptureRequest([375]));
    } catch (BrowserRefused $refused) {
        $failure = $refused;
    }

    $places = framesWithTheToken($failure);

    expect(ini_get('zend.exception_ignore_args'))->toBe('0')
        ->and($failure?->code())->toBe($code)
        ->and(array_merge(...array_column($failure?->getTrace() ?? [], 'args')))->toContain($entry === 'engine' ? 'checkpoint' : 'https://flabs.gen/')
        ->and($places)->toBe([], 'The token stands in '.implode(', ', $places));
})->with(['engine', 'capture'])->with([
    'the sidecar cannot be reached' => [fn (Request $request) => Create::rejectionFor(new ConnectException('no route', $request->toPsrRequest())), 'sidecar_failed'],
    'a redirect that is refused' => [fn () => Factory::response('', 307, ['Location' => 'http://127.0.0.1:4320/moved']), 'sidecar_redirect_refused'],
    'an error status' => [fn () => Factory::response(['error' => 'broken'], 500), 'broken'],
]);

it('finds the token where it is an argument, so the test above can fail', function (): void {
    $send = fn (string $url, array $options) => throw new RuntimeException('x');
    $failure = null;
    try {
        $send('http://127.0.0.1/?token='.TRACED_TOKEN, ['headers' => ['Authorization' => 'Bearer '.TRACED_TOKEN]]);
    } catch (RuntimeException $e) {
        $failure = $e;
    }

    expect(framesWithTheToken($failure))->toHaveCount(2);
});
