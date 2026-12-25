<?php

declare(strict_types=1);

use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult;
use Pest\Evals\Configuration;
use Pest\Evals\Eval\Context;
use Pest\Evals\Eval\Evaluation;
use Pest\Evals\Exceptions\EvalExpectationException;
use Pest\Evals\Plugin;

function answerWithTools(string $text, ToolResult ...$results): AgentResponse
{
    return new AgentResponse('test', $text, new TextUsage, new Meta)
        ->withToolCallsAndResults(collect(), collect($results));
}

beforeEach(function (): void {
    Context::reset();
    Configuration::flush();
    Plugin::resetEvalMode();
    $_SERVER['PEST_EVALS'] = '1';

    $this->seen = [];

    pest()->evals()->judgeUsing(function (Evaluation $evaluation): float {
        $this->seen[] = $evaluation->state;

        return 1.0;
    });
});

afterEach(function (): void {
    Configuration::flush();
    Plugin::resetEvalMode();
});

it('shows the judge what the tools returned', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools(
        'You are owed 147.50.',
        new ToolResult('1', 'get_expenses', ['state' => 'open'], ['owed' => 147.5, 'for' => 'Café']),
        new ToolResult('2', 'get_today', [], 'Tuesday'),
    ))
        ->prompt('What am I owed?')
        ->withToolResults()
        ->toPassJudge('The amount is right.');

    expect($this->seen)->toBe([[
        'input' => 'What am I owed?',
        'tool results' => "get_expenses({\"state\":\"open\"})\n{\"owed\":147.5,\"for\":\"Café\"}\n\nget_today({})\nTuesday",
        'output' => 'You are owed 147.50.',
    ]]);
});

it('shows the judge which tool calls failed or were denied', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools(
        'You are owed 147.50.',
        new ToolResult('1', 'get_expenses', [], 'Connection refused', failed: true),
        new ToolResult('2', 'delete_expense', ['id' => 7], 'Not allowed', denied: true),
        new ToolResult('3', 'get_today', [], 'Tuesday'),
    ))
        ->prompt('What am I owed?')
        ->withToolResults()
        ->toPassJudge('The amount is right.');

    expect($this->seen[0]['tool results'])->toBe(
        "get_expenses({}) [failed]\nConnection refused\n\ndelete_expense({\"id\":7}) [denied]\nNot allowed\n\nget_today({})\nTuesday",
    );
});

it('does not show tool results unless asked', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools('Hi', new ToolResult('1', 'secret', [], 'private')))
        ->prompt('Hello')
        ->toPassJudge('Is polite.');

    expect($this->seen)->toBe([['input' => 'Hello', 'output' => 'Hi']]);
});

it('does not read tool results unless asked', function (bool $repeat): void {
    $resource = fopen('php://memory', 'r');

    $expectation = expect(fn (string $input): AgentResponse => answerWithTools('Hi', new ToolResult('1', 'open', ['handle' => $resource], $resource)))
        ->prompt('Hello');

    ($repeat ? $expectation->repeat(2) : $expectation)->toPassJudge('Is polite.');

    expect($this->seen)->toHaveCount($repeat ? 2 : 1);
})->with(['one sample' => false, 'repeat' => true]);

it('names the tool whose result the judge cannot read', function (): void {
    $resource = fopen('php://memory', 'r');

    expect(fn (string $input): AgentResponse => answerWithTools('Hi', new ToolResult('1', 'open', [], $resource)))
        ->prompt('Hello')
        ->withToolResults()
        ->toPassJudge('Is polite.');
})->throws(EvalExpectationException::class, '[withToolResults()] cannot show the judge the call to [open]: Type is not supported.');

it('says so when no tool was used', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools('Hi'))
        ->prompt('Hello')
        ->withToolResults()
        ->toPassJudge('Is polite.');

    expect($this->seen[0]['tool results'])->toBe('No tools were used.');
});

it('shows each sample its own tool results', function (bool $before): void {
    $count = 0;

    $expectation = expect(function (string $input) use (&$count): AgentResponse {
        $count++;

        return answerWithTools("answer {$count}", new ToolResult('1', 'count', [], "result {$count}"));
    })->prompt('Count');

    $before
        ? $expectation->withToolResults()->repeat(3)->toPassJudge('Counts.')
        : $expectation->repeat(3)->withToolResults()->toPassJudge('Counts.');

    expect(array_column($this->seen, 'tool results', 'output'))->toBe([
        'answer 1' => "count({})\nresult 1",
        'answer 2' => "count({})\nresult 2",
        'answer 3' => "count({})\nresult 3",
    ]);
})->with(['before repeat' => true, 'after repeat' => false]);

it('never cuts the tool results', function (): void {
    $long = str_repeat('x', 500_000);

    expect(fn (string $input): AgentResponse => answerWithTools('Hi', new ToolResult('1', 'read', [], $long)))
        ->prompt('Hello')
        ->withToolResults()
        ->toPassJudge('Is polite.');

    expect($this->seen[0]['tool results'])->toEndWith($long);
});

it('compares each answer with its own tool results, in both orders', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools('new', new ToolResult('1', 'read', [], 'new data')))
        ->prompt('question')
        ->withToolResults()
        ->toBeAsGoodAs(fn (string $input): AgentResponse => answerWithTools('old', new ToolResult('1', 'read', [], 'old data')), 'Is right.');

    expect($this->seen)->toBe([
        [
            'input' => 'question',
            'tool results for answer A' => "read({})\nnew data",
            'answer A' => 'new',
            'tool results for answer B' => "read({})\nold data",
            'answer B' => 'old',
        ],
        [
            'input' => 'question',
            'tool results for answer A' => "read({})\nold data",
            'answer A' => 'old',
            'tool results for answer B' => "read({})\nnew data",
            'answer B' => 'new',
        ],
    ]);
});

it('compares each sample with its own tool results and baseline tool results', function (): void {
    $new = $old = 0;

    expect(function (string $input) use (&$new): AgentResponse {
        $new++;

        return answerWithTools("new {$new}", new ToolResult('1', 'read', [], "new data {$new}"));
    })
        ->prompt('question')
        ->repeat(2)
        ->withToolResults()
        ->toBeAsGoodAs(function (string $input) use (&$old): AgentResponse {
            $old++;

            return answerWithTools("old {$old}", new ToolResult('1', 'read', [], "old data {$old}", failed: true));
        }, 'Is right.');

    expect(array_column($this->seen, 'tool results for answer A', 'answer A'))->toBe([
        'new 1' => "read({})\nnew data 1",
        'old 1' => "read({}) [failed]\nold data 1",
        'new 2' => "read({})\nnew data 2",
        'old 2' => "read({}) [failed]\nold data 2",
    ]);
});

it('refuses a baseline without tool results', function (): void {
    expect(fn (string $input): AgentResponse => answerWithTools('new'))
        ->prompt('question')
        ->withToolResults()
        ->toBeAsGoodAs(fn (string $input): string => 'a saved answer', 'Is right.');
})->throws(EvalExpectationException::class, '[Baseline] returned only text');

it('does not call the baseline when the answer has no tool results', function (): void {
    $calls = 0;

    $compare = function () use (&$calls): void {
        expect(fn (string $input): string => 'new')
            ->prompt('question')
            ->withToolResults()
            ->toBeAsGoodAs(function (string $input) use (&$calls): AgentResponse {
                $calls++;

                return answerWithTools('old');
            }, 'Is right.');
    };

    expect($compare)->toThrow(EvalExpectationException::class, '[Task] returned only text')
        ->and($calls)->toBe(0);
});

it('fails when the closure returns only text', function (): void {
    expect(fn (string $input): string => 'Hi')
        ->prompt('Hello')
        ->withToolResults()
        ->toPassJudge('Is polite.');
})->throws(EvalExpectationException::class, '[Task] returned only text');

it('requires a prompt', function (): void {
    expect('Hi')->withToolResults();
})->throws(EvalExpectationException::class, '[withToolResults()] requires [prompt()]');
