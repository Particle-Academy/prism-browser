<?php

declare(strict_types=1);

namespace Prism\Browser\Support;

use Prism\Browser\Exceptions\BrowserRefused;

/** The sidecar's bearer token, as it is sent. */
final class SidecarToken
{
    /** Without the spaces, tabs and line breaks around it: a token read from a file often ends in a line break. */
    public static function trim(#[\SensitiveParameter] string $token): string
    {
        return trim($token, " \t\r\n");
    }

    /**
     * The token for a header.
     *
     * @throws BrowserRefused `sidecar_failed` when no header can carry it. The HTTP client's own error would show it, in its message or in its trace.
     */
    public static function forHeader(#[\SensitiveParameter] string $token): string
    {
        $token = self::trim($token);
        if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $token) === 1) {
            throw new BrowserRefused('sidecar_failed', 'The browser sidecar token holds a character that cannot stand in a header, such as a line break, so nothing was sent.');
        }

        return $token;
    }
}
