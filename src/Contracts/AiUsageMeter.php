<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Contracts;

use Padosoft\LaravelFlowAI\LlmResult;

/**
 * Host-owned quota and accounting for structured AI calls. `allow()` is
 * asked before every call (false = the node does not call the model and
 * reports the `quota` reason); `record()` is told about every call that was
 * actually made, successful or not. `$context` is the same array the
 * {@see LlmClientResolver} receives, including the tenant keys from the
 * host execution context and `idempotency_key` so a meter (or FinOps)
 * can attribute spend and correlate retries. Each retry calls the model
 * again and must be counted; the key is not a spend-deduplication token.
 * In embedded mode with row security the meter runs outside the store
 * transaction: a custom meter that writes to the database must open its
 * own transaction and set the tenant (for example `SET LOCAL`) first.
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
