<?php

declare(strict_types=1);

use Pest\Evals\Configuration;
use Pest\Evals\Eval\Context;
use Pest\Evals\Eval\Evaluation;
use Pest\Evals\Exceptions\EvalExpectationException;
use Pest\Evals\Plugin;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(function (): void {
    Context::reset();
    Configuration::flush();
    Plugin::resetEvalMode();
    $_SERVER['PEST_EVALS'] = '1';

    pest()->evals()->judgeUsing(function (Evaluation $evaluation): float {
        $good = fn (string $answer): int => (int) str_contains($evaluation->state[$answer], 'good');

        return 0.5 + ($good('answer A') - $good('answer B')) / 2;
    });
});

afterEach(function (): void {
    Configuration::flush();
    Plugin::resetEvalMode();
});

it('passes when the answer holds up against the baseline', function (): void {
    expect(fn (string $input): string => 'good')
        ->prompt('question')
        ->toBeAsGoodAs(fn (string $input): string => 'fine', 'Is helpful.');
});

it('fails when the answer is worse than the baseline', function (): void {
    expect(fn (string $input): string => 'bad')
        ->prompt('question')
        ->toBeAsGoodAs(fn (string $input): string => 'good', 'Is helpful.');
})->throws(ExpectationFailedException::class, 'Pairwise scored 0 on average over 1 samples');

it('averages the samples, because an agent does not always tie with itself', function (array $scores, bool $passes): void {
    $answers = $scores;

    pest()->evals()->judgeUsing(fn (Evaluation $evaluation): float => $evaluation->state['answer B'] === 'baseline'
        ? (float) $evaluation->state['answer A']
        : 1.0 - (float) $evaluation->state['answer B']);

    $compare = fn (): mixed => expect(function (string $input) use (&$answers): string {
        return (string) array_shift($answers);
    })->prompt('question')->repeat(count($scores))->toBeAsGoodAs(fn (string $input): string => 'baseline', 'Is helpful.');

    $passes
        ? $compare()
        : expect($compare)->toThrow(ExpectationFailedException::class, 'on average over 4 samples');
})->with([
    'wins as often as it loses' => [[0.0, 1.0, 0.25, 0.75], true],
    'loses more than it wins' => [[0.0, 0.5, 0.25, 0.25], false],
]);

it('sends the same prompt to the baseline, once per sample', function (): void {
    $prompts = [];

    expect(fn (string $input): string => 'good')
        ->prompt('question')
        ->repeat(3)
        ->toBeAsGoodAs(function (string $input) use (&$prompts): string {
            $prompts[] = $input;

            return 'fine';
        }, 'Is helpful.');

    expect($prompts)->toBe(['question', 'question', 'question']);
});

it('compares each sample with its own baseline answer', function (): void {
    $baselines = [];
    $count = 0;

    pest()->evals()->judgeUsing(function (Evaluation $evaluation) use (&$baselines): float {
        if ($evaluation->state['answer A'] === 'good') {
            $baselines[] = $evaluation->state['answer B'];
        }

        return 0.5;
    });

    expect(fn (string $input): string => 'good')
        ->prompt('question')
        ->repeat(2)
        ->toBeAsGoodAs(function (string $input) use (&$count): string {
            return 'baseline '.++$count;
        }, 'Is helpful.');

    expect($baselines)->toBe(['baseline 1', 'baseline 2']);
});

it('requires a prompt to send to the baseline', function (): void {
    expect('an answer')->toBeAsGoodAs(fn (string $input): string => 'fine', 'Is helpful.');
})->throws(EvalExpectationException::class, '[toBeAsGoodAs()] requires [prompt()]');

it('does not call the baseline when the threshold is invalid', function (): void {
    $calls = 0;

    $compare = function () use (&$calls): void {
        expect(fn (string $input): string => 'good')
            ->prompt('question')
            ->repeat(3)
            ->toBeAsGoodAs(function (string $input) use (&$calls): string {
                $calls++;

                return 'fine';
            }, 'Is helpful.', 1.5);
    };

    expect($compare)->toThrow(InvalidArgumentException::class, 'between 0.0 and 1.0')
        ->and($calls)->toBe(0);
});

it('tolerates a slight loss in one order, but not in both', function (float $swapped, bool $passes): void {
    pest()->evals()->judgeUsing(fn (Evaluation $evaluation): float => $evaluation->state['answer A'] === 'new' ? 0.25 : $swapped);

    $compare = fn (): mixed => expect(fn (string $input): string => 'new')
        ->prompt('question')
        ->toBeAsGoodAs(fn (string $input): string => 'old', 'Is helpful.');

    $passes ? $compare() : expect($compare)->toThrow(ExpectationFailedException::class, 'scored 0.25 on average');
})->with([
    'one order' => [0.5, true],
    'both orders' => [0.75, false],
]);
