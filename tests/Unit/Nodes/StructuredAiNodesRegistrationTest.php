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
use Padosoft\LaravelFlowAI\Nodes\AiAnalyzeNode;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use Padosoft\LaravelFlowAI\Nodes\AiSummarizeNode;
use Padosoft\LaravelFlowAI\Nodes\AiWriteNode;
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

    public function test_ai_scrivi_and_ai_riassumi_are_in_the_catalog_with_out_port(): void
    {
        $registry = $this->app->make(NodeRegistry::class);

        $write = $registry->get('ai.scrivi');
        $this->assertSame(AiWriteNode::class, $write->handlerClass);
        $this->assertSame(['prompt', 'fields', 'max_chars', 'in'], array_map(static fn ($port) => $port->key, $write->inputs));
        $this->assertSame(['out'], array_map(static fn ($port) => $port->key, $write->outputs));

        $summary = $registry->get('ai.riassumi');
        $this->assertSame(AiSummarizeNode::class, $summary->handlerClass);
        $this->assertSame(['fields', 'max_chars', 'in'], array_map(static fn ($port) => $port->key, $summary->inputs));
        $this->assertSame(['out'], array_map(static fn ($port) => $port->key, $summary->outputs));
    }

    public function test_ai_scrivi_reads_its_config(): void
    {
        config(['laravel-flow-ai.write.timeout_seconds' => 9, 'laravel-flow-ai.write.default_max_chars' => 50]);
        $client = new FakeStructuredClient([new LlmResult(true, ['testo' => 'ciao'], null, 1, 1, 'm')]);
        $this->app->instance(LlmClientResolver::class, new RecordingResolver($client));

        $node = $this->app->make(AiWriteNode::class);
        $node->execute(new NodeContext('run-1', 'def', 'n1', ['prompt' => 'Scrivi']));

        $this->assertSame(9, $client->calls()[0]['timeout']);
        $this->assertSame(50, $client->calls()[0]['schema']['properties']['testo']['maxLength']);
        $this->assertSame(14, $node->timeoutSeconds());
    }

    public function test_ai_analizza_is_in_the_catalog_with_its_two_exits(): void
    {
        $definition = $this->app->make(NodeRegistry::class)->get('ai.analizza');

        $this->assertSame(AiAnalyzeNode::class, $definition->handlerClass);
        $this->assertSame('ai', $definition->category);
        $this->assertSame(['ok', 'non_riuscito'], array_map(static fn ($port) => $port->key, $definition->outputs));
        $this->assertSame(
            ['prompt', 'fields', 'schema', 'timeout', 'model', 'in'],
            array_map(static fn ($port) => $port->key, $definition->inputs),
        );
    }

    public function test_ai_analizza_reads_its_config(): void
    {
        config([
            'laravel-flow-ai.analyze.default_timeout' => 6,
            'laravel-flow-ai.analyze.max_timeout_seconds' => 12,
            'laravel-flow-ai.analyze.instructions' => 'Host instructions',
            'laravel-flow-ai.structured.queue' => 'procedure-ai',
        ]);
        $client = new FakeStructuredClient([new LlmResult(true, ['a' => 'x'], null, 1, 1, 'm')]);
        $meter = new RecordingUsageMeter;
        $this->app->instance(LlmClientResolver::class, new RecordingResolver($client));
        $this->app->instance(AiUsageMeter::class, $meter);

        $node = $this->app->make(AiAnalyzeNode::class);
        $result = $node->execute(new NodeContext('run-1', 'def', 'n1', [
            'prompt' => 'analizza',
            'schema' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string']]],
        ]));

        $this->assertSame(['ok'], $result->activePorts);
        $this->assertSame('procedure-ai', $node->queue());
        $this->assertSame(6, $client->calls()[0]['timeout']);
        $this->assertSame('Host instructions', $client->calls()[0]['instructions']);
        $this->assertSame(17, $node->timeoutSeconds());
        $this->assertCount(1, $meter->records);
    }
}
