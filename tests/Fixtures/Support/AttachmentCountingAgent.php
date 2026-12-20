<?php

declare(strict_types=1);

namespace Pest\Evals\Tests\Fixtures\Support;

final readonly class AttachmentCountingAgent
{
    /**
     * @param  array<int, mixed>  $attachments
     */
    public function prompt(string $input, array $attachments = []): string
    {
        return $input.' with '.count($attachments).' attachments';
    }
}
