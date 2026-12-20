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
        $outputs = array_values($outputs);
        $samples = count($outputs);
        $results = [];

        foreach ($outputs as $index => $sampleOutput) {
            $reference = is_array($expected) ? ($expected[$index] ?? null) : $expected;
            $result = (is_array($scorer) ? $scorer[$index] : $scorer)->score($input, $sampleOutput, $reference);

            if ($average) {
                $results[] = $result;

                continue;
            }

            $this->report(new Scored($result, $threshold, $input, $sampleOutput, $reference, $index + 1, $samples));

            $prefix = $samples > 1 ? 'Sample #'.($index + 1).': ' : '';

            expect($result->score)->toBeGreaterThanOrEqual(
                $threshold,
                $prefix.class_basename($result->scorer)." scored {$result->score} (threshold: {$threshold}). {$result->reasoning}",
            );
        }

        if ($results !== []) {
            $this->assertMean($results, $outputs, $threshold, $input, $expected);
        }
    }

    public function ensureValidThreshold(float $threshold): void
    {
        if ($threshold < 0.0 || $threshold > 1.0) {
            throw new InvalidArgumentException("The threshold must be between 0.0 and 1.0, [{$threshold}] given.");
        }
    }

    /**
     * @param  non-empty-list<ScorerResult>  $results
     * @param  list<string>  $outputs
     * @param  array<int, string>|string|null  $expected
     */
    private function assertMean(array $results, array $outputs, float $threshold, string $input, array|string|null $expected): void
    {
        $samples = count($results);
        $scores = array_map(fn (ScorerResult $result): float => $result->score, $results);
        $mean = round(array_sum($scores) / $samples, 10);

        foreach ($results as $index => $result) {
            $reference = is_array($expected) ? ($expected[$index] ?? null) : $expected;

            $this->report(new Scored($result, $threshold, $input, $outputs[$index], $reference, $index + 1, $samples, $mean));
        }

        $lowest = (int) array_search(min($scores), $scores, true);
        $scorerName = class_basename($results[$lowest]->scorer);

        expect($mean)->toBeGreaterThanOrEqual($threshold, $samples === 1
            ? "{$scorerName} scored {$mean} (threshold: {$threshold}). {$results[$lowest]->reasoning}"
            : "{$scorerName} scored {$mean} on average over {$samples} samples (threshold: {$threshold}). Scores: ".implode(', ', $scores).'. Lowest is sample #'.($lowest + 1).": {$results[$lowest]->reasoning}");
    }

    private function report(Scored $event): void
    {
        Configuration::dispatchScored($event);

        if (! Plugin::isVerbose()) {
            return;
        }

        $this->panel->render(
            scorer: class_basename($event->result->scorer),
            threshold: $event->threshold,
            passed: $event->passed,
            input: $event->input,
            output: $event->output,
            reasoning: $event->result->reasoning,
            score: $event->result->score,
            sample: $event->sample,
            samples: $event->samples,
            mean: $event->samples > 1 ? $event->mean : null,
        );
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
