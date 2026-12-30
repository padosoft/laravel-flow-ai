<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Contracts;

use Padosoft\LaravelFlowAI\Support\AiContext;

/**
 * Picks the {@see LlmClient} for one call from the run's context — for
 * example the tenant's own provider key, or a cheaper model for a given
 * customer. `$context` is {@see AiContext::from()}:
 * the host execution context (e.g. `['tenant' => 'acme']`) plus `run_id`,
 * `node_id`, `definition`, `metadata` and `idempotency_key`.
 *
 * @api
 */
interface LlmClientResolver
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function resolve(array $context): LlmClient;
}
