<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes;

use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeRegistry;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;

final class StructuredAiNodesRegistrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    public function test_ai_decide_is_in_the_catalog_with_its_three_exits(): void
    {
        $definition = $this->app->make(NodeRegistry::class)->get('ai.decide');

        $this->assertSame(AiDecideNode::class, $definition->handlerClass);
        $this->assertSame('ai', $definition->category);
        $this->assertSame(['si', 'no', 'non_deciso'], array_map(static fn ($port) => $port->key, $definition->outputs));
        $this->assertSame(
            ['prompt', 'fields', 'timeout', 'model', 'in'],
            array_map(static fn ($port) => $port->key, $definition->inputs),
        );
    }

    public function test_ai_decide_reads_its_config_and_uses_the_bound_resolver_and_meter(): void
    {
        config([
            'laravel-flow-ai.decide.default_timeout_seconds' => 7,
            'laravel-flow-ai.decide.instructions' => 'Host instructions',
            'laravel-flow-ai.structured.queue' => 'automazioni-ai',
        ]);
        $client = new FakeStructuredClient([new LlmResult(true, ['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 1], null, 1, 1, 'm')]);
        $meter = new RecordingUsageMeter;
        $this->app->instance(LlmClientResolver::class, new RecordingResolver($client));
        $this->app->instance(AiUsageMeter::class, $meter);

        $node = $this->app->make(AiDecideNode::class);
        $node->execute(new NodeContext('run-1', 'def', 'n1', ['prompt' => 'ok?']));

        $this->assertInstanceOf(DeclaresQueue::class, $node);
        $this->assertSame('automazioni-ai', $node->queue());
        $this->assertSame(7, $client->calls()[0]['timeout']);
        $this->assertSame('Host instructions', $client->calls()[0]['instructions']);
        $this->assertCount(1, $meter->records);
    }
}
