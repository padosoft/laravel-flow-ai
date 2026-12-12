<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Contracts;

use Padosoft\LaravelFlowAI\LlmResult;

/**
 * Host-owned quota and accounting for structured AI calls. `allow()` is
 * asked before every call (false = the node does not call the model and
 * reports the `quota` reason); `record()` is told about every call that was
 * actually made, successful or not. `$context` is the same array the
 * {@see LlmClientResolver} receives.
 *
 * @api
 */
interface AiUsageMeter
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function allow(array $context): bool;

    /**
     * @param  array<string, mixed>  $context
     */
    public function record(array $context, LlmResult $r): void;
}
