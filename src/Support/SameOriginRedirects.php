<?php

declare(strict_types=1);

namespace Prism\Browser\Support;

use Closure;
use GuzzleHttp\ClientInterface;
use Illuminate\Http\Client\PendingRequest;
use Prism\Browser\Exceptions\BrowserRefused;
use Stringable;
use Throwable;

/**
 * Redirect handling for requests to the browser sidecar.
 *
 * A redirect is followed only when it keeps the scheme, host and effective
 * port of the configured sidecar URL. Anything else is refused before the next
 * request is sent, so the other server receives nothing. The HTTP client's own
 * redirect handling drops `Authorization` on a cross-origin hop but still sends
 * the request, with the headers the application adds and on a 307 or 308 with
 * its body, to wherever the response pointed.
 *
 * Every hop is checked against the configured origin rather than the previous
 * hop, which is the same answer when each hop must match, and needs nothing
 * from the request objects.
 *
 * The application's own `allow_redirects` setting, from the request's options or
 * else from a client set with setClient(), is read by hopLimit(). When it turned
 * redirects off, nothing is followed. When it allows fewer than 5 hops, that
 * smaller limit holds. Its own `on_redirect` hook, when it can be called, is
 * still called, but only for a hop that passed the origin check.
 */
final class SameOriginRedirects
{
    /** The most redirects a sidecar call follows, whatever the application allows. */
    private const MAX_HOPS = 5;

    /** curl's number for it, written out so that ext-curl is not required. */
    private const CURLOPT_FOLLOWLOCATION = 52;

    /**
     * The request, restricted to same-origin redirects, or left following none
     * when redirects were already turned off for it. Refused with the code
     * `redirect_option_refused` when the HTTP client is set to follow
     * redirects by itself.
     *
     * @param  Closure(): Throwable  $refusal  what to throw when the origin changes
     */
    public static function apply(PendingRequest $request, string $url, Closure $refusal): PendingRequest
    {
        $given = $request->getOptions();
        // The request's options over the client's own, as the HTTP client merges them.
        $options = $given + self::clientOptions($request);
        $refused = self::followedByHandler($options, ClientInterface::MAJOR_VERSION);
        if ($refused !== null) {
            throw new BrowserRefused('redirect_option_refused', "The HTTP client is set to follow redirects by itself, with the option {$refused}. Remove that option and use `allow_redirects` instead. The request was not sent.");
        }
        $setting = array_key_exists('allow_redirects', $options) ? $options['allow_redirects'] : true;
        if (is_array($setting) && ! array_key_exists('allow_redirects', $given)) {
            // An option of the request replaces the client's whole setting, so the rest of it is passed on.
            $request = $request->withOptions(['allow_redirects' => $setting]);
        }
        $hops = self::hopLimit($setting);

        // Sent on as an explicit false, so it reads the same to every client version.
        if ($hops === null) {
            return $request->withOptions(['allow_redirects' => false]);
        }

        $hook = is_array($setting) && isset($setting['on_redirect']) && is_callable($setting['on_redirect'])
            ? $setting['on_redirect']
            : null;

        return $request->withOptions(self::options($url, $refusal, $hops, $hook));
    }

    /**
     * The client's own options, or none when it does not tell. A client that
     * wraps another may tell its own and not the inner one's.
     *
     * @return array<array-key, mixed>
     */
    private static function clientOptions(PendingRequest $request): array
    {
        try {
            $config = $request->buildClient()->getConfig();
        } catch (Throwable) {
            $config = null;
        }

        return is_array($config) ? $config : [];
    }

    /**
     * The option that has curl or PHP's stream wrapper follow redirects by
     * itself, or null when none does. Neither the address nor the number of
     * hops could be checked then, also when `allow_redirects` is off.
     *
     * Only what the options say: one that a middleware sets later is not in
     * them. Which handler will send is not known here, so either option counts.
     * Guzzle 8 refuses both options itself.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $options  the request's options over the client's
     * @param  int  $guzzle  the installed major version
     */
    public static function followedByHandler(array $options, int $guzzle): ?string
    {
        if ($guzzle >= 8) {
            return null;
        }
        $curl = $options['curl'] ?? null;
        if (is_array($curl) && (bool) ($curl[self::CURLOPT_FOLLOWLOCATION] ?? false)) {
            return 'CURLOPT_FOLLOWLOCATION';
        }
        $context = $options['stream_context'] ?? null;
        $http = is_array($context) ? ($context['http'] ?? null) : null;

        return is_array($http) && (bool) ($http['follow_location'] ?? false) ? 'stream_context.http.follow_location' : null;
    }

    /**
     * @param  Closure(): Throwable  $refusal  what to throw when the origin changes
     * @param  int  $hops  follow at most this many redirects (1 to 5)
     * @param  callable|null  $hook  the application's own on_redirect, called only after the origin check passes
     * @return array{allow_redirects: array{max: int, on_redirect: Closure}}
     */
    public static function options(string $url, Closure $refusal, int $hops = self::MAX_HOPS, ?callable $hook = null): array
    {
        $origin = self::origin($url);

        return ['allow_redirects' => [
            'max' => max(1, min($hops, self::MAX_HOPS)),
            'on_redirect' => static function (mixed $request, mixed $response, Stringable $next) use ($origin, $refusal, $hook): void {
                if ($origin === null || self::origin((string) $next) !== $origin) {
                    throw $refusal();
                }
                if ($hook !== null) {
                    $hook($request, $response, $next);
                }
            },
        ]];
    }

    /**
     * How many hops an `allow_redirects` setting allows, or null when it
     * allows none. One definition, kept identical in prism-mcp,
     * prism-human-plus and prism-browser.
     *
     * `true` is the default of five; any other value that is not an array is
     * off; an empty array is off; an array without `max` takes the default. A
     * `max` counts when it is a whole number of 1 or more, written as an integer
     * or as digits, and is off otherwise, also where Guzzle 7 would follow
     * (`true`, a text, a fraction such as 2.5). The result is never above five.
     *
     * @internal
     */
    public static function hopLimit(mixed $setting): ?int
    {
        if ($setting === true) {
            return self::MAX_HOPS;
        }
        if (! is_array($setting) || $setting === []) {
            return null;
        }
        if (! array_key_exists('max', $setting)) {
            return self::MAX_HOPS;
        }

        $max = $setting['max'];
        if (is_string($max) && preg_match('/^[0-9]+$/D', $max) === 1) {
            $max = (int) $max;
        }
        if (! is_int($max) || $max < 1) {
            return null;
        }

        return min($max, self::MAX_HOPS);
    }

    /**
     * `scheme://host:port`, with the port made explicit, or null when one of the
     * three is not known.
     */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'http' => 80,
            'https' => 443,
            default => null,
        };

        return $port === null ? null : $scheme.'://'.strtolower($parts['host']).':'.$port;
    }
}
