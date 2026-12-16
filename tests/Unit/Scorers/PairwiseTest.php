<?php

declare(strict_types=1);

use Pest\Evals\Configuration;
use Pest\Evals\Eval\Evaluation;
use Pest\Evals\Scorers\Pairwise;

beforeEach(fn () => Configuration::flush());

afterEach(fn () => Configuration::flush());

it('asks the same question twice with the answers swapped', function (): void {
    $evaluations = [];

    pest()->evals()->judgeUsing(function (Evaluation $evaluation) use (&$evaluations): float {
        $evaluations[] = $evaluation;

        return 1.0;
    });

    new Pairwise('Names the capital.')->score('capital of France?', 'Paris', 'Lyon');

    expect($evaluations)->toHaveCount(2)
        ->and($evaluations[0]->state)->toBe(['input' => 'capital of France?', 'answer A' => 'Paris', 'answer B' => 'Lyon'])
        ->and($evaluations[0]->question)->toContain('Names the capital.')
        ->and($evaluations[0]->labels())->each->toContain('nswer')
        ->and($evaluations[1]->state)->toBe(['input' => 'capital of France?', 'answer A' => 'Lyon', 'answer B' => 'Paris'])
        ->and($evaluations[1]->question)->toBe($evaluations[0]->question);
});

it('cancels out a judge that always prefers the first answer', function (): void {
    pest()->evals()->judgeUsing(fn (Evaluation $evaluation): float => 1.0);

    $result = new Pairwise('anything')->score('q', 'same', 'same');

    expect($result->score)->toBe(0.5);
});

it('requires a baseline answer', function (): void {
    new Pairwise('anything')->score('q', 'a');
})->throws(InvalidArgumentException::class, 'baseline');
