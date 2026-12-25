<?php

declare(strict_types=1);

namespace Pest\Evals\Exceptions;

use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class EvalExpectationException extends RuntimeException
{
    public static function missingPrompt(): self
    {
        return new self('[repeat()] requires [prompt()] to be called first.');
    }

    public static function missingPromptForToolResults(): self
    {
        return new self('[withToolResults()] requires [prompt()] to be called first.');
    }

    public static function missingToolResults(string $agentName): self
    {
        return new self("[withToolResults()] requires the agent's response, but [{$agentName}] returned only text. Return the response itself from the closure.");
    }

    public static function unreadableToolResult(string $toolName, Throwable $previous): self
    {
        return new self("[withToolResults()] cannot show the judge the call to [{$toolName}]: {$previous->getMessage()}.", previous: $previous);
    }

    public static function missingPromptToCompare(): self
    {
        return new self('[toBeAsGoodAs()] requires [prompt()] to be called first.');
    }

    public static function invalidBaseline(string $baseline): self
    {
        return new self("[toBeAsGoodAs()] requires an agent class, an agent instance or a closure as the baseline, but [{$baseline}] is not a class. To compare with a saved answer, return it from a closure.");
    }

    public static function invalidRepeatCount(int $count): self
    {
        return new self("[repeat()] requires at least 1 sample, [{$count}] given.");
    }

    public static function repeatAlreadyCalled(): self
    {
        return new self('[repeat()] may only be called once per [prompt()].');
    }
}
