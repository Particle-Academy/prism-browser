<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;
use Prism\Browser\Support\SameOriginRedirects;

require_once __DIR__.'/../Support/RedirectLoopback.php';

/*
 * curl and PHP's stream wrapper can follow redirects by themselves, below the point where this package checks them.
 * With Guzzle 7 the package refuses a request with such an option. Guzzle 8 refuses the options itself.
 * Either way no request is made.
 */

/** @return array<string, mixed> */
function followingOption(string $option, mixed $value): array
{
    return $option === 'CURLOPT_FOLLOWLOCATION' ? ['curl' => [CURLOPT_FOLLOWLOCATION => $value]] : ['stream_context' => ['http' => ['follow_location' => $value]]];
}

/**
 * Laravel's HTTP client with options given in one of the ways an application has.
 *
 * @param  array<string, mixed>  $given
 * @param  (callable(): mixed)|null  $handler
 */
function factoryWith(string $way, array $given, ?callable $handler = null): Factory
{
    $http = new class($way, $given, $handler) extends Factory
    {
        /** @param array<string, mixed> $given */
        public function __construct(private string $way, private array $given, private mixed $handler)
        {
            parent::__construct();
        }

        protected function newPendingRequest(): PendingRequest
        {
            $request = parent::newPendingRequest();
            if ($this->way === 'own client') {
                return $request->setClient(new Client([...$this->given, ...($this->handler === null ? [] : ['handler' => HandlerStack::create($this->handler)])]));
            }
            if ($this->handler !== null) {
                $request->setHandler($this->handler);
            }

            return $this->way === 'one request' ? $request->withOptions($this->given) : $request;
        }
    };

    return $way === 'global options' ? $http->globalOptions($given) : $http;
}

/** The code and message one call is refused with, or null and what it returned. */
function sidecarOutcome(string $entry, Factory $http, string $baseUrl): array
{
    $token = 'fake-sidecar-token-0000000000000000000001';
    try {
        return [null, $entry === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), $baseUrl, $token, 5))->checkpoint('att_1')
            : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), $baseUrl, $token))->capture('https://flabs.gen/', new CaptureRequest([375]))];
    } catch (BrowserRefused $refused) {
        return [$refused->code(), $refused->getMessage()];
    }
}

it('sends nothing when the HTTP client is set to follow redirects by itself', function (string $entry, string $way, string $option, string $handler, mixed $redirects = null): void {
    $sidecar = RedirectLoopback::start('127.0.0.1');
    $elsewhere = RedirectLoopback::start('127.0.0.2');

    try {
        $sidecar->answer([['match' => '/v1/', 'status' => 307, 'location' => $elsewhere->origin().'/landed']]);
        $given = [...followingOption($option, true), ...($redirects === null ? [] : ['allow_redirects' => $redirects])];

        $outcome = sidecarOutcome($entry, factoryWith($way, $given, $handler === 'stream handler' ? new StreamHandler : null), $sidecar->origin());

        expect($elsewhere->requests())->toBe([])
            ->and($sidecar->requests())->toBe([])
            ->and($outcome)->toBe(ClientInterface::MAJOR_VERSION < 8
                ? ['redirect_option_refused', "The HTTP client is set to follow redirects by itself, with the option {$option}. Remove that option and use `allow_redirects` instead. The request was not sent."]
                : ['sidecar_failed', 'The request to the browser sidecar failed.']);
    } finally {
        $sidecar->stop();
        $elsewhere->stop();
    }
})->with([
    'curl option, curl, global options' => ['engine', 'global options', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, one request' => ['engine', 'one request', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, own client' => ['engine', 'own client', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, curl, capture' => ['capture', 'global options', 'CURLOPT_FOLLOWLOCATION', 'curl'],
    'curl option, stream handler' => ['engine', 'global options', 'CURLOPT_FOLLOWLOCATION', 'stream handler'],
    'stream option, stream handler, global options' => ['engine', 'global options', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, stream handler, one request' => ['engine', 'one request', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, stream handler, own client' => ['engine', 'own client', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, stream handler, capture' => ['capture', 'own client', 'stream_context.http.follow_location', 'stream handler'],
    'stream option, curl' => ['engine', 'global options', 'stream_context.http.follow_location', 'curl'],
    'curl option with redirects off' => ['engine', 'global options', 'CURLOPT_FOLLOWLOCATION', 'curl', false],
    'curl option with redirects off, own client' => ['engine', 'own client', 'CURLOPT_FOLLOWLOCATION', 'curl', false],
    'stream option with redirects off' => ['engine', 'global options', 'stream_context.http.follow_location', 'stream handler', false],
    'curl option with one redirect allowed' => ['engine', 'global options', 'CURLOPT_FOLLOWLOCATION', 'curl', ['max' => 1]],
]);

it('follows a redirect on the same address with other curl options set', function (string $way): void {
    $sidecar = RedirectLoopback::start('127.0.0.1');

    try {
        $sidecar->answer([['match' => '/v1/', 'status' => 307, 'location' => '/landed']], body: '{"checkpoint":"cp_1"}');

        expect(sidecarOutcome('engine', factoryWith($way, ['curl' => [CURLOPT_TCP_KEEPALIVE => 1]]), $sidecar->origin()))->toBe([null, 'cp_1'])
            ->and($sidecar->requests())->toHaveCount(2);
    } finally {
        $sidecar->stop();
    }
})->with(['global options', 'one request', 'own client']);

/** The options that reach the handler for one call, or null when nothing is sent. */
function optionsAtTheHandler(string $way, array $given): ?array
{
    $seen = null;
    sidecarOutcome('engine', factoryWith($way, $given, function ($request, array $options) use (&$seen) {
        $seen = $options;

        return Create::promiseFor(new Response(200, [], '{"checkpoint":"cp_1"}'));
    }), 'http://127.0.0.1:4319');

    return $seen;
}

it('leaves these options as the application gave them', function (string $way, array $given): void {
    $seen = optionsAtTheHandler($way, $given);

    expect(array_intersect_key($seen ?? [], ['curl' => 1, 'stream_context' => 1]))->toBe($given)
        ->and($seen['allow_redirects']['max'] ?? null)->toBe(5);
})->with(['global options', 'one request', 'own client'])->with([
    'other curl options' => [['curl' => [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_CAINFO => 'ca.pem']]],
    'other options of the stream wrapper' => [['stream_context' => ['http' => ['request_fulluri' => true], 'ssl' => ['cafile' => 'ca.pem']]]],
    'the curl option, false' => [['curl' => [CURLOPT_TCP_KEEPALIVE => 1, CURLOPT_FOLLOWLOCATION => false]]],
    'the curl option, 0' => [['curl' => [CURLOPT_FOLLOWLOCATION => 0]]],
    'the option of the stream wrapper, 0' => [['stream_context' => ['http' => ['follow_location' => 0]]]],
]);

it('reads the options of a request over those of its client', function (): void {
    $following = followingOption('CURLOPT_FOLLOWLOCATION', true);
    $other = ['curl' => [CURLOPT_TCP_KEEPALIVE => 1]];

    // The HTTP client takes the whole array from the request when it has one.
    expect(SameOriginRedirects::followedByHandler($other + $following, 7))->toBeNull()
        ->and(SameOriginRedirects::followedByHandler($following + $other, 7))->toBe('CURLOPT_FOLLOWLOCATION');
});

it('names the option that follows redirects by itself', function (array $options, ?string $name): void {
    expect(SameOriginRedirects::followedByHandler($options, 7))->toBe($name)
        ->and(SameOriginRedirects::followedByHandler($options, 8))->toBeNull();
})->with([
    'curl, true' => [['curl' => [52 => true]], 'CURLOPT_FOLLOWLOCATION'],
    'curl, 1' => [['curl' => [52 => 1]], 'CURLOPT_FOLLOWLOCATION'],
    'curl, text' => [['curl' => [52 => '1']], 'CURLOPT_FOLLOWLOCATION'],
    'curl, another way to follow' => [['curl' => [52 => 2]], 'CURLOPT_FOLLOWLOCATION'],
    'stream wrapper, 1' => [['stream_context' => ['http' => ['follow_location' => 1]]], 'stream_context.http.follow_location'],
    'stream wrapper, true' => [['stream_context' => ['http' => ['follow_location' => true]]], 'stream_context.http.follow_location'],
    'curl, false' => [['curl' => [52 => false]], null],
    'curl, the text 0' => [['curl' => [52 => '0']], null],
    'curl, null' => [['curl' => [52 => null]], null],
    'no array' => [['curl' => 'x', 'stream_context' => 'y'], null],
    'no array inside' => [['stream_context' => ['http' => 'y']], null],
    'nothing' => [[], null],
]);

it('uses the number curl has for the option', function (): void {
    expect(CURLOPT_FOLLOWLOCATION)->toBe(52);
});
