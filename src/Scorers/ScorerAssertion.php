<?php

declare(strict_types=1);

namespace Pest\Evals\Scorers;

use InvalidArgumentException;
use Pest\Evals\Configuration;
use Pest\Evals\Contracts\RequiresEmbeddings;
use Pest\Evals\Contracts\RequiresJudge;
use Pest\Evals\Eval\Context;
use Pest\Evals\Events\Scored;
use Pest\Evals\Plugin;
use Pest\Evals\Support\VerbosePanel;

/**
 * @internal
 */
final class ScorerAssertion
{
    public function __construct(
        private readonly VerbosePanel $panel = new VerbosePanel,
    ) {}

    /**
     * @param  Scorer|non-empty-array<int, Scorer>  $scorer  One scorer for every output, or one per output.
     * @param  array<int, string>  $outputs
     * @param  array<int, string>|string|null  $expected  One reference for every output, or one per output.
     * @param  bool  $average  Hold the mean score to the threshold instead of every sample.
     */
    public function assert(Scorer|array $scorer, array $outputs, float $threshold, ?Context $context = null, array|string|null $expected = null, bool $average = false): void
    {
        $this->ensureValidThreshold($threshold);

        if (! $this->shouldScore(is_array($scorer) ? $scorer[0] : $scorer)) {
            expect($outputs)->each->toBeString();

            return;
        }

        $input = $context instanceof Context ? $context->prompt : '';
        $samples = count($outputs);
        $scores = [];

        foreach (array_values($outputs) as $index => $sampleOutput) {
            $reference = is_array($expected) ? ($expected[$index] ?? null) : $expected;
            $result = (is_array($scorer) ? $scorer[$index] : $scorer)->score($input, $sampleOutput, $reference);

            $scorerName = class_basename($result->scorer);
            $event = new Scored(
                result: $result,
                threshold: $threshold,
                input: $input,
                output: $sampleOutput,
                expected: $reference,
                sample: $index + 1,
                samples: $samples,
            );

            Configuration::dispatchScored($event);

            if (Plugin::isVerbose()) {
                $this->panel->render(
                    scorer: $scorerName,
                    threshold: $threshold,
                    passed: $event->passed,
                    input: $input,
                    output: $sampleOutput,
                    reasoning: $result->reasoning,
                    score: $result->score,
                    sample: $index + 1,
                    samples: $samples,
                );
            }

            if ($average) {
                $scores[] = $result->score;

                continue;
            }

            $prefix = $samples > 1 ? 'Sample #'.($index + 1).': ' : '';

            expect($result->score)->toBeGreaterThanOrEqual(
                $threshold,
                "{$prefix}{$scorerName} scored {$result->score} (threshold: {$threshold}). {$result->reasoning}",
            );
        }

        if ($scores !== []) {
            $mean = array_sum($scores) / $samples;

            expect($mean)->toBeGreaterThanOrEqual(
                $threshold,
                class_basename($result->scorer)." scored {$mean} on average over {$samples} samples (threshold: {$threshold}). Last sample: {$result->reasoning}",
            );
        }
    }

    public function ensureValidThreshold(float $threshold): void
    {
        if ($threshold < 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException("The threshold must be between 0.0 and 1.0, [{$threshold}] given.");
        }
    }

    private function shouldScore(Scorer $scorer): bool
    {
        if (Plugin::isEvalMode()) {
            return true;
        }

        if ($scorer instanceof RequiresJudge && ! Configuration::usesStubbedJudge()) {
            return false;
        }

        return ! $scorer instanceof RequiresEmbeddings || ! Configuration::usesDefaultEmbeddings();
    }
}
