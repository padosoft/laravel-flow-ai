<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support;

use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\LlmResult;

final class RecordingUsageMeter implements AiUsageMeter
{
    /** @var list<array<string, mixed>> */
    public array $allowed = [];

    /** @var list<array{context: array<string, mixed>, result: LlmResult}> */
    public array $records = [];

    public function __construct(private readonly bool $allow = true) {}

    public function allow(array $context): bool
    {
        $this->allowed[] = $context;

        return $this->allow;
    }

    public function record(array $context, LlmResult $r): void
    {
        $this->records[] = ['context' => $context, 'result' => $r];
    }
}
