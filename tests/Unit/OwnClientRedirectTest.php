<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;

/*
 * The redirect setting of a Guzzle client the application gives to Laravel's HTTP client with setClient().
 * It can turn sidecar redirects off or lower their number. It never raises the number, and never allows another origin.
 */

/** Guzzle's client, answering getConfig() as it is told to. */
final class TellingClient extends Client
{
    public ?Closure $tells = null;

    public function getConfig(?string $option = null)
    {
        return $this->tells instanceof Closure ? ($this->tells)() : parent::getConfig($option);
    }
}

/**
 * How many requests one call sends when the sidecar redirects $hops times, and the code it is refused with.
 *
 * @param  array<string, mixed>  $setting  options of the application's client
 * @param  array<string, mixed>  $given  global options of Laravel's HTTP client
 * @return array{0: int, 1: ?string}
 */
function ownClientRequests(array $setting, int $hops, string $entry, string $location = '/moved', array $given = [], ?Closure $tells = null): array
{
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([...array_fill(0, $hops, new Response(307, ['Location' => $location])), new Response(200, [], '{"checkpoint":"cp_1"}')]));
    $stack->push(Middleware::history($sent));
    $client = new TellingClient(['handler' => $stack, ...$setting]);
    $client->tells = $tells;
    $http = new class($client) extends Factory
    {
        public function __construct(private Client $own)
        {
            parent::__construct();
        }

        protected function newPendingRequest(): PendingRequest
        {
            return parent::newPendingRequest()->setClient($this->own);
        }
    };
    $http->globalOptions($given);
    $token = 'fake-sidecar-token-0000000000000000000001';

    try {
        $entry === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), 'http://127.0.0.1:4319', $token, 5))->checkpoint('att_1')
            : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), 'http://127.0.0.1:4319', $token))->capture('https://flabs.gen/', new CaptureRequest([375]));
    } catch (BrowserRefused $refused) {
        return [count($sent), $refused->code()];
    }

    return [count($sent), null];
}

/** The engine reads the answer; capture followed the redirect too, then refuses an answer that is not a picture. */
function answeredBy(string $entry): ?string
{
    return $entry === 'engine' ? null : 'malformed_sidecar_response';
}

dataset('both callers', ['engine', 'capture']);

it('keeps the redirect setting of a client given with setClient()', function (array $setting, int $hops, int $requests, bool $answered, string $entry): void {
    expect(ownClientRequests($setting, $hops, $entry))->toBe([$requests, $answered ? answeredBy($entry) : 'sidecar_failed']);
})->with([
    'none' => [[], 1, 2, true],
    'off' => [['allow_redirects' => false], 1, 1, false],
    'max 1 and two redirects' => [['allow_redirects' => ['max' => 1]], 2, 2, false],
    'max 0' => [['allow_redirects' => ['max' => 0]], 1, 1, false],
    'true and five redirects' => [['allow_redirects' => true], 5, 6, true],
    'true and six redirects' => [['allow_redirects' => true], 6, 6, false],
    'an array without max' => [['allow_redirects' => ['strict' => true]], 5, 6, true],
])->with('both callers');

it('does not let that client allow more', function (int $hops, string $location, int $requests, string $code, string $entry): void {
    expect(ownClientRequests(['allow_redirects' => ['max' => 50]], $hops, $entry, $location))->toBe([$requests, $code]);
})->with([
    'a sixth redirect' => [6, '/moved', 6, 'sidecar_failed'],
    'another origin' => [1, 'http://127.0.0.2:4319/moved', 1, 'sidecar_redirect_refused'],
])->with('both callers');

it('puts the options of the request before the setting of that client', function (mixed $own, mixed $given, int $hops, int $requests, bool $answered, string $entry): void {
    expect(ownClientRequests(['allow_redirects' => $own], $hops, $entry, given: ['allow_redirects' => $given]))
        ->toBe([$requests, $answered ? answeredBy($entry) : 'sidecar_failed']);
})->with([
    'on before off' => [false, true, 1, 2, true],
    'off before on' => [true, false, 1, 1, false],
    'max 3 before max 1' => [['max' => 1], ['max' => 3], 3, 4, true],
])->with('both callers');

it('sends as usual when that client does not tell its setting', function (Closure $tells, string $entry): void {
    expect(ownClientRequests([], 1, $entry, tells: $tells))->toBe([2, answeredBy($entry)])
        ->and(ownClientRequests([], 6, $entry, tells: $tells))->toBe([6, 'sidecar_failed']);
})->with([
    'it throws' => [fn () => throw new RuntimeException('not here')],
    'nothing' => [fn () => null],
    'a text' => [fn () => 'no'],
    'an object' => [fn () => new stdClass],
    'an array without it' => [fn () => ['timeout' => 1]],
])->with('both callers');

it('says that the request failed, not that the sidecar could not be reached', function (string $entry): void {
    $message = null;
    $http = new Factory;
    $http->globalRequestMiddleware(fn () => throw new InvalidArgumentException('of the application'));
    try {
        $entry === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), 'http://127.0.0.1:4319', str_repeat('t', 32), 5))->checkpoint('att_1')
            : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), 'http://127.0.0.1:4319', str_repeat('t', 32)))->capture('https://flabs.gen/', new CaptureRequest([375]));
    } catch (BrowserRefused $refused) {
        $message = [$refused->code(), $refused->getMessage(), $refused->getPrevious()];
    }

    expect($message)->toBe(['sidecar_failed', 'The request to the browser sidecar failed.', null]);
})->with('both callers');
