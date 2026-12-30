<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Llm;

use Illuminate\Container\Container;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Contracts\CompletionClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Llm\ContainerLlmClientResolver;
use Padosoft\LaravelFlowAI\Llm\Exceptions\LlmClientUnavailableException;
use Padosoft\LaravelFlowAI\Llm\FakeDriver;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\Llm\LlmResponse;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\LlmPromptNode;
use Padosoft\LaravelFlowAI\Support\AiContext;
use Padosoft\LaravelFlowAI\Support\UnlimitedUsageMeter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StructuredContractsTest extends TestCase
{
    public function test_completion_client_keeps_the_old_contract(): void
    {
        $driver = new FakeDriver([
            new LlmResponse(content: '{"ok":true}', model: 'claude-x', promptTokens: 1, completionTokens: 1),
        ]);

        self::assertInstanceOf(CompletionClient::class, $driver);

        $result = (new LlmPromptNode($driver))->execute(
            new NodeContext('run-1', 'definition', 'node-1', ['template' => 'Hi', 'model' => 'claude-x']),
        );

        self::assertTrue($result->success);
        self::assertSame(['ok' => true], $result->outputs['result']);
    }

    public function test_resolver_returns_container_client(): void
    {
        $container = new Container;
        $client = new FakeStructuredClient([]);
        $container->instance(LlmClient::class, $client);

        self::assertSame($client, (new ContainerLlmClientResolver($container))->resolve(['tenant' => 'acme']));
    }

    public function test_resolver_without_binding_throws_unavailable(): void
    {
        $this->expectException(LlmClientUnavailableException::class);

        (new ContainerLlmClientResolver(new Container))->resolve([]);
    }

    public function test_ai_context_merges_host_context_and_run_identity(): void
    {
        $context = new NodeContext(
            flowRunId: 'run-9',
            definitionName: 'automazione-1',
            nodeId: 'decide',
            inputs: [],
            executionContext: ['tenant' => 'acme', 'run_id' => 'host-owned'],
            metadata: ['automazione_id' => 7],
            idempotencyKey: 'idem-1',
        );

        self::assertSame([
            'tenant' => 'acme',
            'run_id' => 'host-owned',
            'node_id' => 'decide',
            'definition' => 'automazione-1',
            'metadata' => ['automazione_id' => 7],
            'idempotency_key' => 'idem-1',
        ], AiContext::from($context));
    }

    public function test_ai_context_lets_the_host_keep_its_own_idempotency_key(): void
    {
        $context = new NodeContext(
            flowRunId: 'run-9',
            definitionName: 'automazione-1',
            nodeId: 'decide',
            inputs: [],
            executionContext: ['tenant' => 'acme', 'idempotency_key' => 'host-owned'],
            idempotencyKey: 'engine-key',
        );

        self::assertSame('host-owned', AiContext::from($context)['idempotency_key']);
        self::assertSame('acme', AiContext::from($context)['tenant']);
    }

    public function test_fake_structured_client_replays_script_and_records_calls(): void
    {
        $first = new LlmResult(ok: true, data: ['a' => 1], error: null, inputTokens: 3, outputTokens: 4, model: 'small');
        $client = new FakeStructuredClient([$first, new RuntimeException('boom')]);

        self::assertSame($first, $client->structured('sys', 'user', ['type' => 'object'], 20));

        try {
            $client->structured('sys2', 'user2', [], 5, false);
            self::fail('The scripted exception was not thrown.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame([
            ['instructions' => 'sys', 'prompt' => 'user', 'schema' => ['type' => 'object'], 'timeout' => 20, 'economico' => true],
            ['instructions' => 'sys2', 'prompt' => 'user2', 'schema' => [], 'timeout' => 5, 'economico' => false],
        ], $client->calls());

        $this->expectException(RuntimeException::class);
        $client->structured('x', 'y', [], 1);
    }

    public function test_llm_result_carries_provider_and_latency(): void
    {
        $result = new LlmResult(true, ['x' => 1], null, 1, 2, 'm', 'openai', 120);

        self::assertSame('openai', $result->provider);
        self::assertSame(120, $result->latencyMs);
        self::assertSame('', (new LlmResult(false, null, LlmResult::ERROR_TIMEOUT, 0, 0, ''))->provider);
    }

    public function test_unlimited_usage_meter_always_allows(): void
    {
        $meter = new UnlimitedUsageMeter;
        $meter->record([], new LlmResult(true, [], null, 1, 1, 'm'));

        self::assertTrue($meter->allow(['tenant' => 'acme']));
    }
}
