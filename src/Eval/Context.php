<?php

declare(strict_types=1);

namespace Pest\Evals\Eval;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\TextResponse;
use Pest\Evals\Exceptions\EvalExpectationException;
use Pest\Evals\Support\ToolResults;
use Pest\Expectation;
use Stringable;
use WeakMap;

/**
 * @internal
 */
final class Context
{
    public private(set) bool $showsToolResults = false;

    /**
     * @var WeakMap<object, self>|null
     */
    private static ?WeakMap $contexts = null;

    /**
     * @var (Closure(string): (string|Stringable))|null
     */
    private ?Closure $resolvedTask = null;

    /**
     * @var array<int, Collection<int, ToolResult>|null>
     */
    private array $toolResults = [];

    /**
     * @param  string|Closure(string): (string|Stringable)|Agent  $agent
     * @param  array<int, mixed>  $attachments
     */
    public function __construct(
        public readonly string|Closure|Agent $agent,
        public readonly string $prompt,
        public readonly string $agentName,
        public readonly array $attachments = [],
    ) {}

    /**
     * @template TValue
     *
     * @param  Expectation<TValue>  $expectation
     */
    public static function bind(Expectation $expectation, self $context): void
    {
        self::$contexts ??= new WeakMap;
        self::$contexts[$expectation] = $context;
    }

    /**
     * @template TValue
     *
     * @param  Expectation<TValue>  $expectation
     */
    public static function for(Expectation $expectation): ?self
    {
        return self::$contexts[$expectation] ?? null;
    }

    public static function reset(): void
    {
        self::$contexts = null;
    }

    /**
     * @return array<int, string>
     */
    public function resolveOutputs(): array
    {
        $this->resolvedTask = $this->resolveTask($this->agent);

        return $this->resolveAdditionalOutputs(1);
    }

    /**
     * @return array<int, string>
     */
    public function resolveAdditionalOutputs(int $count): array
    {
        if (! $this->resolvedTask instanceof Closure) {
            throw EvalExpectationException::missingPrompt();
        }

        $task = $this->resolvedTask;
        $outputs = [];

        for ($i = 0; $i < $count; $i++) {
            $response = $task($this->prompt);

            $this->toolResults[] = $response instanceof TextResponse ? $response->toolResults : null;
            $outputs[] = $response instanceof Stringable ? (string) $response : $response;
        }

        return $outputs;
    }

    public function showToolResults(): void
    {
        $this->showsToolResults = true;
    }

    /**
     * @return array<int, string>
     */
    public function shownToolResults(): array
    {
        if (! $this->showsToolResults) {
            return [];
        }

        return array_map(
            fn (?Collection $results): string => $results instanceof Collection ? ToolResults::describe($results) : throw EvalExpectationException::missingToolResults($this->agentName),
            $this->toolResults,
        );
    }

    /**
     * @return Closure(string): (string|Stringable)
     */
    private function resolveTask(string|Closure|Agent $agent): Closure
    {
        if ($agent instanceof Closure) {
            return $agent;
        }

        if ($agent instanceof Agent) {
            $attachments = $this->attachments;

            return fn (string $input): Stringable => $agent->prompt($input, $attachments);
        }

        $attachments = $this->attachments;

        return function (string $input) use ($agent, $attachments): string|Stringable {
            $instance = match (true) {
                class_exists(Container::class) => Container::getInstance()->make($agent),
                default => new $agent(),
            };

            return $instance->prompt($input, $attachments); // @phpstan-ignore method.nonObject, return.type
        };
    }
}
