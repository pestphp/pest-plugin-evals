<?php

declare(strict_types=1);

use Pest\Evals\Configuration;
use Pest\Evals\Eval\Context;
use Pest\Evals\Eval\Evaluation;
use Pest\Evals\Eval\Verdict;
use Pest\Evals\Events\Scored;
use Pest\Evals\Exceptions\EvalExpectationException;
use Pest\Evals\Plugin;
use Pest\Evals\Scorers\Pairwise;
use Pest\Evals\Tests\Fixtures\Agents\InstanceGreetingAgent;
use Pest\Evals\Tests\Fixtures\Support\AttachmentCountingAgent;
use Pest\Evals\Tests\Fixtures\Support\ContainerGreeting;
use Pest\Expectation;
use Pest\Support\Container;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @param  array<int, float>  $scores
 */
function compareScores(array $scores, float $threshold = Pairwise::DEFAULT_THRESHOLD): Expectation
{
    $answers = $scores;

    pest()->evals()->judgeUsing(fn (Evaluation $evaluation): Verdict => new Verdict(
        $evaluation->state['answer B'] === 'baseline' ? (float) $evaluation->state['answer A'] : 1.0 - (float) $evaluation->state['answer B'],
        'candidate '.($evaluation->state['answer B'] === 'baseline' ? $evaluation->state['answer A'] : $evaluation->state['answer B']),
    ));

    return expect(function (string $input) use (&$answers): string {
        return (string) array_shift($answers);
    })->prompt('question')->repeat(count($scores))->toBeAsGoodAs(fn (string $input): string => 'baseline', 'Is helpful.', $threshold);
}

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
})->throws(ExpectationFailedException::class, 'Pairwise scored 0 (threshold: 0.3).');

it('averages the samples, because an agent does not always tie with itself', function (array $scores, bool $passes): void {
    $compare = fn (): Expectation => compareScores($scores);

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

    $passes ? $compare() : expect($compare)->toThrow(ExpectationFailedException::class, 'scored 0.25 (threshold: 0.3)');
})->with([
    'one order' => [0.5, true],
    'both orders' => [0.75, false],
]);

it('holds the mean to the given threshold', function (float $threshold, bool $passes): void {
    $compare = fn (): Expectation => compareScores([0.5, 0.75], $threshold);

    $passes ? $compare() : expect($compare)->toThrow(ExpectationFailedException::class, "(threshold: {$threshold})");
})->with([
    'below the mean' => [0.6, true],
    'above the mean' => [0.65, false],
]);

it('passes when the mean equals the threshold, whatever the rounding', function (): void {
    compareScores([0.7, 0.7, 0.7], 0.7);
});

it('explains a failure with the scores and the lowest sample', function (): void {
    expect(fn (): Expectation => compareScores([0.25, 0.0, 0.0, 1.0, 0.0]))->toThrow(
        ExpectationFailedException::class,
        'Pairwise scored 0.25 on average over 5 samples (threshold: 0.3). Scores: 0.25, 0, 0, 1, 0. Lowest is sample #2: As answer A: candidate 0',
    );
});

it('reports every sample with the result of the mean', function (array $scores, float $mean, bool $passed): void {
    $events = [];

    pest()->evals()->afterScored(function (Scored $event) use (&$events): void {
        $events[] = [$event->result->score, $event->mean, $event->passed, $event->expected, $event->sample, $event->samples];
    });

    $compare = fn (): Expectation => compareScores($scores);

    $passed ? $compare() : expect($compare)->toThrow(ExpectationFailedException::class);

    expect($events)->toBe([
        [$scores[0], $mean, $passed, 'baseline', 1, 2],
        [$scores[1], $mean, $passed, 'baseline', 2, 2],
    ]);
})->with([
    'a passing mean' => [[0.0, 1.0], 0.5, true],
    'a failing mean' => [[0.5, 0.0], 0.25, false],
]);

it('can be negated', function (): void {
    expect(fn (string $input): string => 'bad')
        ->prompt('question')
        ->not->toBeAsGoodAs(fn (string $input): string => 'good', 'Is helpful.');
});

it('accepts an agent instance as the baseline', function (): void {
    $answers = [];

    pest()->evals()->judgeUsing(function (Evaluation $evaluation) use (&$answers): float {
        $answers[] = $evaluation->state['answer B'];

        return 0.5;
    });

    expect(fn (string $input): string => 'good')
        ->prompt('question')
        ->toBeAsGoodAs(new InstanceGreetingAgent(new ContainerGreeting('Hi')), 'Is helpful.');

    expect($answers)->toBe(['Hi question', 'good']);
});

it('sends the attachments to the baseline, once per sample', function (): void {
    $answers = [];

    pest()->evals()->judgeUsing(function (Evaluation $evaluation) use (&$answers): float {
        $answers[] = $evaluation->state['answer A'];

        return 0.5;
    });

    expect(fn (string $input): string => 'good')
        ->prompt('question', ['file'])
        ->repeat(2)
        ->toBeAsGoodAs(AttachmentCountingAgent::class, 'Is helpful.');

    expect($answers)->toBe(['good', 'question with 1 attachments', 'good', 'question with 1 attachments']);
});

it('refuses a saved answer as the baseline', function (): void {
    expect(fn (string $input): string => 'good')
        ->prompt('question')
        ->toBeAsGoodAs('The capital is Paris.', 'Is helpful.');
})->throws(EvalExpectationException::class, '[The capital is Paris.] is not a class. To compare with a saved answer, return it from a closure.');

it('shows the mean next to the score of each sample', function (): void {
    $container = Container::getInstance();
    $output = $container->get(OutputInterface::class);
    $buffer = new BufferedOutput(OutputInterface::VERBOSITY_VERBOSE);
    $container->add(OutputInterface::class, $buffer);

    try {
        compareScores([0.0, 1.0]);
    } finally {
        $container->add(OutputInterface::class, $output);
    }

    expect($buffer->fetch())
        ->toContain('Score: 0 / 100 (mean of all samples: 50 / 100)')
        ->toContain('Score: 100 / 100 (mean of all samples: 50 / 100)')
        ->not->toContain('FAIL');
});
