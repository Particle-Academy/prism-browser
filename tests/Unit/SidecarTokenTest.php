<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Contracts\BrowserEngine;
use Prism\Browser\Engine\PlaywrightSidecarEngine;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\PrismBrowserServiceProvider;
use Prism\Browser\Security\BrowserPolicy;

/*
 * The sidecar token as it is sent. A token read from a file often ends in a line break, and one that cannot stand in a
 * header is refused before any request, without being shown.
 */

const SIDECAR_TOKEN = 'first-half-0123456789-second-half-0123456789';

/** @return array{0: list<string>, 1: ?BrowserRefused} the Authorization headers that were sent, and the refusal */
function sentWithToken(string $from, #[SensitiveParameter] string $token): array
{
    $sent = [];
    $http = new Factory;
    $http->fake(function (Request $request) use (&$sent) {
        $sent[] = $request->header('Authorization')[0] ?? '';

        return Factory::response(['ok' => true, 'captures' => []]);
    });

    try {
        $from === 'engine'
            ? (new PlaywrightSidecarEngine($http, new BrowserPolicy(['example.com']), 'http://127.0.0.1:4319', $token))->close('one')
            : (new PageCapture($http, CaptureOrigins::parse('https://example.com'), 'http://127.0.0.1:4319', $token))->capture('https://example.com/', new CaptureRequest([375]));
    } catch (BrowserRefused $refused) {
        return [$sent, $refused];
    }

    return [$sent, null];
}

it('sends the token without white space around it', function (string $from, string $before, string $after): void {
    [$sent] = sentWithToken($from, $before.SIDECAR_TOKEN.$after);

    expect($sent)->toBe(['Bearer '.SIDECAR_TOKEN]);
})->with(['engine', 'capture'])->with([
    'nothing' => ['', ''],
    'a line feed after it' => ['', "\n"],
    'a carriage return and a line feed after it' => ['', "\r\n"],
    'a space after it' => ['', ' '],
    'a space before it' => [' ', ''],
    'a tab before it' => ["\t", ''],
    'a line feed before it' => ["\n", ''],
]);

it('sends a token with a tab, a space or an accent inside as it is', function (string $from, string $inside): void {
    $token = str_replace('-second', $inside.'second', SIDECAR_TOKEN);

    expect(sentWithToken($from, $token)[0])->toBe(['Bearer '.$token]);
})->with(['engine', 'capture'])->with(['a tab' => "\t", 'a space' => ' ', 'an accent' => 'é']);

it('refuses a token that cannot stand in a header, sends nothing and does not show it', function (string $from, string $inside): void {
    ini_set('zend.exception_ignore_args', '0');
    [$sent, $refused] = sentWithToken($from, str_replace('-second', $inside.'second', SIDECAR_TOKEN));

    expect($sent)->toBe([])
        ->and($refused?->code())->toBe('sidecar_failed')
        ->and($refused?->getMessage())->toContain('cannot stand in a header')
        ->and((string) $refused)->not->toContain('first-ha')
        ->and($refused?->getPrevious())->toBeNull();

    foreach ($refused?->getTrace() ?? [] as $frame) {
        if (str_starts_with($frame['class'] ?? '', 'Prism\\Browser\\')) {
            foreach ($frame['args'] ?? [] as $argument) {
                expect(is_string($argument) && str_contains($argument, 'first-half'))->toBeFalse();
            }
        }
    }
})->with(['engine', 'capture'])->with([
    'a line feed' => "\n",
    'a carriage return' => "\r",
    'a null character' => "\0",
    'an escape character' => "\x1b",
    'a delete character' => "\x7f",
]);

it('counts the 32 characters of the configured token without white space around it', function (string $service, string $token, bool $accepted): void {
    $before = Container::getInstance();
    $app = new Application(sys_get_temp_dir());
    $app->instance('config', new Repository(['prism-browser' => ['sidecar' => ['token' => $token, 'url' => 'http://127.0.0.1:4319'], 'capture' => ['origins' => 'https://example.com']]]));
    (new PrismBrowserServiceProvider($app))->register();

    try {
        $made = $app->make($service);
        expect($accepted)->toBeTrue()->and($made)->toBeInstanceOf($service);
    } catch (RuntimeException $refused) {
        expect($refused->getMessage())->toBe('PRISM_BROWSER_TOKEN must contain at least 32 characters.')->and($accepted)->toBeFalse();
    } finally {
        Container::setInstance($before);
    }
})->with([BrowserEngine::class, PageCapture::class])->with([
    '32 characters and a line feed' => [str_repeat('t', 32)."\n", true],
    '31 characters and a line feed' => [str_repeat('t', 31)."\n", false],
    'white space only' => [str_repeat(' ', 40), false],
]);
