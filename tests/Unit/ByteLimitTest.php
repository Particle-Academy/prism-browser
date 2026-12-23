<?php

declare(strict_types=1);

use Prism\Browser\Data\Observation;
use Prism\Browser\Security\ObservationGuard;

it('counts the JSON before it is escaped, so the model can read more than the limit', function (): void {
    $observation = new Observation('obs-1', 'https://p.test/?a=1&b=2', 'https://p.test', 'T', [], [str_repeat('<', 5000)]);

    expect(strlen((new ObservationGuard(6000))->guard($observation)))->toBe(30656);
});
