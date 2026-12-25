<?php

declare(strict_types=1);

namespace Pest\Evals\Events;

use Pest\Evals\Scorers\ScorerResult;

final readonly class Scored
{
    public bool $passed;

    /**
     * @param  float|null  $mean  The mean score of all samples, when the mean decides the result instead of each sample.
     */
    public function __construct(
        public ScorerResult $result,
        public float $threshold,
        public string $input,
        public string $output,
        public ?string $expected,
        public int $sample,
        public int $samples,
        public ?float $mean = null,
    ) {
        $this->passed = $mean === null ? $result->passed($threshold) : $mean >= $threshold;
    }
}
