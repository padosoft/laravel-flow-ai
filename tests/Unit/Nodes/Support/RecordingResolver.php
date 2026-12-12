<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support;

use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;

final class RecordingResolver implements LlmClientResolver
{
    /** @var list<array<string, mixed>> */
    public array $contexts = [];

    public function __construct(private readonly LlmClient $client) {}

    public function resolve(array $context): LlmClient
    {
        $this->contexts[] = $context;

        return $this->client;
    }
}
