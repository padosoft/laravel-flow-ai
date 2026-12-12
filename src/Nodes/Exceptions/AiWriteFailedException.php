<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Nodes\Exceptions;

use RuntimeException;

/**
 * A text-producing AI node (`ai.scrivi`, `ai.riassumi`) could not produce
 * its text. `$reason` is the machine-readable code: `quota`, `unavailable`,
 * `timeout`, `invalid_response` or `provider_error`.
 *
 * @api
 */
final class AiWriteFailedException extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The AI node could not write its text: {$reason}.");
    }
}
