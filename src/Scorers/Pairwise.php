<?php

declare(strict_types=1);

namespace Pest\Evals\Scorers;

use InvalidArgumentException;
use Pest\Evals\Contracts\RequiresJudge;
use Pest\Evals\Eval\Evaluation;
use Pest\Evals\Support\Judge;

/**
 * @internal
 */
final class Pairwise implements RequiresJudge, Scorer
{
    public const float DEFAULT_THRESHOLD = 0.3;

    public function __construct(
        private readonly string $criteria,
        private readonly ?string $toolResults = null,
        private readonly ?string $baselineToolResults = null,
    ) {}

    public function score(string $input, string $output, ?string $expected = null): ScorerResult
    {
        if ($expected === null) {
            throw new InvalidArgumentException('The [Pairwise] scorer requires a baseline answer to compare against.');
        }

        $first = $this->compare($input, [$output, $this->toolResults], [$expected, $this->baselineToolResults]);
        $swapped = $this->compare($input, [$expected, $this->baselineToolResults], [$output, $this->toolResults]);

        return new ScorerResult(
            score: ($first->score + 1.0 - $swapped->score) / 2,
            reasoning: "As answer A: {$first->reasoning} As answer B, where answer A is the baseline: {$swapped->reasoning}",
            scorer: self::class,
        );
    }

    /**
     * @param  array{string, string|null}  $a  An answer and its tool results.
     * @param  array{string, string|null}  $b  An answer and its tool results.
     */
    private function compare(string $input, array $a, array $b): ScorerResult
    {
        return Judge::evaluate(self::class, new Evaluation(
            state: array_filter([
                'input' => $input,
                'tool results for answer A' => $a[1],
                'answer A' => $a[0],
                'tool results for answer B' => $b[1],
                'answer B' => $b[0],
            ], fn (?string $value): bool => $value !== null),
            question: "Which answer is better? Use only these criteria: {$this->criteria}",
            levels: [
                'Answer B is clearly better' => 0.0,
                'Answer B is slightly better' => 0.25,
                'Both answers are equally good' => 0.5,
                'Answer A is slightly better' => 0.75,
                'Answer A is clearly better' => 1.0,
            ],
        ));
    }
}
