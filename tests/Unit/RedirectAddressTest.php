<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Security\BrowserPolicy;

/**
 * Every address that is asked when the sidecar redirects one call once.
 *
 * @return list<string>
 */
function askedAddresses(string $location, string $entry): array
{
    $sent = [];
    $stack = HandlerStack::create(new MockHandler([new Response(307, ['Location' => $location]), new Response(200, [], '{"checkpoint":"cp_1"}')]));
    $stack->push(Middleware::history($sent));
    $http = new class(new Client(['handler' => $stack])) extends Factory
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

    try {
        $entry === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['flabs.gen']), 'http://127.0.0.1:4319', str_repeat('t', 32), 5))->checkpoint('att_1')
            : (new PageCapture($http, CaptureOrigins::parse('https://flabs.gen'), 'http://127.0.0.1:4319', str_repeat('t', 32)))->capture('https://flabs.gen/', new CaptureRequest([375]));
    } catch (BrowserRefused|HttpClientException|GuzzleException) {
        // Capture refuses an answer that is not a picture; what was asked is looked at below.
    }

    return array_map(fn (array $one): string => (string) $one['request']->getUri(), $sent);
}

it('asks for the address a redirect names, whichever way its accents are written', function (string $location, string $address, string $entry): void {
    $asked = askedAddresses($location, $entry);

    expect($asked)->toHaveCount(2)->and($asked[1])->toBe('http://127.0.0.1:4319'.$address);
})->with([
    'as UTF-8' => ["/\u{E9}t\u{E9}", '/%C3%A9t%C3%A9'],
    'percent-encoded' => ['/%C3%A9t%C3%A9', '/%C3%A9t%C3%A9'],
    'both' => ["/\u{E9}t%C3%A9?q=\u{E9}", '/%C3%A9t%C3%A9?q=%C3%A9'],
])->with(['engine', 'capture']);

it('asks for no other address when the one a redirect names is not valid UTF-8', function (string $entry): void {
    // Guzzle's older URI class reads it as no address and asks the first one again; newer ones refuse it.
    expect(array_unique(askedAddresses("/\xE9t\xE9", $entry)))->toHaveCount(1);
})->with(['engine', 'capture']);
