<?php

declare(strict_types=1);

namespace Prism\Browser\Exceptions;

use Prism\Prism\Contracts\HasMessageForModel;

/**
 * What the model asked for was refused, and it can ask for something else.
 *
 * The model reads this message. Every other BrowserRefused is about the
 * sidecar, the store or the setup, and goes to the application instead. Write
 * the message here, never with the words of a page, the sidecar or another
 * exception.
 */
final class RequestRefused extends BrowserRefused implements HasMessageForModel {}
