<?php

declare(strict_types=1);

namespace Pest\Evals\Support;

use JsonException;
use Laravel\Ai\Responses\Data\ToolResult;
use Pest\Evals\Exceptions\EvalExpectationException;

/**
 * @internal
 */
final class ToolResults
{
    /**
     * @param  iterable<int, ToolResult>  $results
     */
    public static function describe(iterable $results): string
    {
        $described = [];

        foreach ($results as $result) {
            try {
                $value = is_string($result->result) ? $result->result : self::encode($result->result);
                $arguments = self::encode((object) $result->arguments);
            } catch (JsonException $exception) {
                throw EvalExpectationException::unreadableToolResult($result->name, $exception);
            }

            $status = ($result->failed ? ' [failed]' : '').($result->denied ? ' [denied]' : '');
            $described[] = "{$result->name}({$arguments}){$status}\n{$value}";
        }

        return $described === [] ? 'No tools were used.' : implode("\n\n", $described);
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
