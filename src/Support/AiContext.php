<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Support;

use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;

/**
 * Builds the context array handed to {@see LlmClientResolver}
 * and {@see AiUsageMeter}: the host
 * execution context captured at dispatch (e.g. the tenant) plus the run
 * identity and the node's idempotency key. Host keys always win — a host
 * that already puts `run_id` or `idempotency_key` in its context keeps its
 * own value.
 *
 * @api
 */
final class AiContext
{
    /**
     * @return array<string, mixed>
     */
    public static function from(NodeContext $c): array
    {
        return $c->executionContext + [
            'run_id' => $c->flowRunId,
            'node_id' => $c->nodeId,
            'definition' => $c->definitionName,
            'metadata' => $c->metadata,
            'idempotency_key' => $c->idempotencyKey,
        ];
    }
}
