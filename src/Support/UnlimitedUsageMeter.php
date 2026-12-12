<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Support;

use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\LlmResult;

/**
 * Default meter: no quota, nothing recorded. Bind your own
 * {@see AiUsageMeter} (or set `laravel-flow-ai.structured.usage_meter`) to
 * enforce per-tenant limits.
 *
 * @api
 */
final class UnlimitedUsageMeter implements AiUsageMeter
{
    public function allow(array $context): bool
    {
        return true;
    }

    public function record(array $context, LlmResult $r): void {}
}
