<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Orchestra\Testbench\TestCase;
use Prism\Browser\BrowserManager;
use Prism\Browser\Contracts\BrowserEngine;
use Prism\Browser\Data\BrowserAction;
use Prism\Browser\Data\Observation;
use Prism\Browser\Enums\ActionKind;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Browser\Exceptions\RequestRefused;
use Prism\Browser\Security\BrowserPolicy;
use Prism\Browser\Security\ObservationGuard;
use Prism\Browser\Stores\InMemoryAttachmentStore;
use Prism\Browser\Tools\BrowserToolset;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;

uses(TestCase::class);

const FIXED_TEXT = 'Tool execution error: the tool failed and gave no result. It may already have done part of its work. Trying again with the same input may not help.';

/** An engine that counts what it is asked to do, and can fail. */
function countingEngine(?Throwable $failure = null, string $text = 'Example'): BrowserEngine
{
    return new class($failure, $text) implements BrowserEngine
    {
        public int $done = 0;

        public function __construct(private ?Throwable $failure, private string $text) {}

        public function open(string $attachmentId, ?string $checkpoint = null): void {}

        public function navigate(string $attachmentId, string $url): Observation
        {
            return $this->observation();
        }

        public function observe(string $attachmentId): Observation
        {
            return $this->observation();
        }

        public function act(string $attachmentId, BrowserAction $action): Observation
        {
            return $this->observation();
        }

        public function checkpoint(string $attachmentId): ?string
        {
            return null;
        }

        public function close(string $attachmentId): void {}

        private function observation(): Observation
        {
            $this->done++;

            return $this->failure instanceof Throwable ? throw $this->failure : new Observation('obs_'.$this->done, 'https://example.com', 'https://example.com', 'Example', [], [$this->text]);
        }
    };
}

/** @return array{array<string, Tool>, BrowserManager, string} the tools by name, their manager and the id of the attachment */
function browserTools(BrowserEngine $engine): array
{
    $policy = new BrowserPolicy(['example.com', 'localhost'], [ActionKind::Click, ActionKind::Scroll]);
    $manager = new BrowserManager($engine, new InMemoryAttachmentStore, $policy);
    $id = $manager->open('session:one')->id;
    $tools = [];

    foreach ((new BrowserToolset($manager, new ObservationGuard(1000)))->forAttachment('session:one', $id) as $tool) {
        $tools[$tool->name()] = $tool;
    }

    return [$tools, $manager, $id];
}

/** @param array<string, mixed> $arguments */
function textOfRefusal(Tool $tool, array $arguments = []): string
{
    $answer = $tool->handle(...$arguments);

    expect($answer)->toBeInstanceOf(ToolError::class);

    return $answer->message;
}

function refusalOf(Closure $call): BrowserRefused
{
    try {
        $call();
    } catch (BrowserRefused $refused) {
        return $refused;
    }

    throw new LogicException('Expected a refusal.');
}

beforeEach(function (): void {
    Exceptions::fake();
});

it('answers the model with the text of a refused address and opens nothing', function (string $url, string $words, string $code): void {
    [$tools, $manager, $id] = browserTools($engine = countingEngine());

    expect(textOfRefusal($tools['browser_navigate'], ['url' => $url]))->toContain($words)
        ->and($engine->done)->toBe(0);

    $refused = refusalOf(fn () => $manager->navigate('session:one', $id, $url));
    expect($refused)->toBeInstanceOf(RequestRefused::class)
        ->and($refused->code())->toBe($code);
    Exceptions::assertNothingReported();
})->with([
    ['example.com', 'requires an absolute URL', 'invalid_url'],
    ['https://user:word@example.com', 'may not contain credentials', 'url_credentials_refused'],
    ['http://example.com', 'requires HTTPS', 'https_required'],
    ['https://localhost', 'private or loopback address [localhost]', 'private_address_refused'],
    ['https://other.test', 'does not allow host [other.test]', 'host_not_allowed'],
    ['https://example.com:8443', 'does not allow port [8443]', 'port_not_allowed'],
]);

it('answers the model with the text of a refused action and does nothing', function (string $kind, string $observation, string $words): void {
    [$tools] = browserTools($engine = countingEngine());
    $tools['browser_observe']->handle();

    expect(textOfRefusal($tools['browser_act'], ['kind' => $kind, 'observation_id' => $observation, 'ref' => 'e1']))->toContain($words)
        ->and($engine->done)->toBe(1);
    Exceptions::assertNothingReported();
})->with([
    'an unknown kind' => ['drag', 'obs_1', 'That is not a browser action. The actions are: click, fill, select, press, scroll, hover. Nothing was done.'],
    'a kind outside the policy' => ['fill', 'obs_1', 'does not allow action [fill]'],
    'an old observation' => ['click', 'obs_0', 'no longer current'],
]);

it('tells the model that the attachment is closed', function (): void {
    [$tools, $manager, $id] = browserTools($engine = countingEngine());
    $manager->close('session:one', $id);

    expect(textOfRefusal($tools['browser_observe']))->toContain('Browser attachment is [closed]')
        ->and($engine->done)->toBe(0);
    Exceptions::assertNothingReported();
});

it('tells the model that the work is done when the observation is over the limit', function (): void {
    [$tools] = browserTools($engine = countingEngine(text: str_repeat('x', 1001)));

    expect(textOfRefusal($tools['browser_navigate'], ['url' => 'https://example.com']))->toContain('exceeds the declared byte budget', 'has already been done')->not->toContain('xxx')
        ->and($engine->done)->toBe(1);
    Exceptions::assertNothingReported();
});

it('answers the model with a fixed text and reports every other failure', function (BrowserRefused $failure): void {
    [$tools] = browserTools(countingEngine($failure));

    expect(textOfRefusal($tools['browser_observe']))->toBe(FIXED_TEXT);
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (BrowserRefused $e): bool => $e->code() === $failure->code());
})->with([
    'the sidecar failed' => fn () => new BrowserRefused('sidecar_failed', 'The words of the sidecar.'),
    'the sidecar refused with a code of the policy' => fn () => new BrowserRefused('host_not_allowed', 'The words of the sidecar.'),
    'the store changed' => fn () => new BrowserRefused('stale_generation', 'The words of the store.'),
]);

it('reports an attachment that does not exist or belongs to another owner', function (): void {
    [, $manager, $id] = browserTools(countingEngine());
    $toolset = new BrowserToolset($manager, new ObservationGuard(1000));

    expect(textOfRefusal($toolset->forAttachment('session:two', $id)[1]))->toBe(FIXED_TEXT)
        ->and(textOfRefusal($toolset->forAttachment('session:one', 'browser_none')[1]))->toBe(FIXED_TEXT);
    Exceptions::assertReportedCount(2);
});
