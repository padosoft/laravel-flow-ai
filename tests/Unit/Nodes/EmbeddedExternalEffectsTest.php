<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Nodes;

use Closure;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Executor\Attributes\Retry;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\CompletionClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\FakeDriver;
use Padosoft\LaravelFlowAI\Llm\LlmRequest;
use Padosoft\LaravelFlowAI\Llm\LlmResponse;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Mcp\Transport\FakeMcpTransport;
use Padosoft\LaravelFlowAI\Mcp\Transport\FakeMcpTransportFactory;
use Padosoft\LaravelFlowAI\Mcp\Transport\McpTransport;
use Padosoft\LaravelFlowAI\Mcp\Transport\McpTransportFactory;
use Padosoft\LaravelFlowAI\Nodes\AiAnalyzeNode;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use Padosoft\LaravelFlowAI\Nodes\AiSummarizeNode;
use Padosoft\LaravelFlowAI\Nodes\AiWriteNode;
use Padosoft\LaravelFlowAI\Nodes\BoundedAgentNode;
use Padosoft\LaravelFlowAI\Nodes\LlmPromptNode;
use Padosoft\LaravelFlowAI\Nodes\McpClientNode;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingResolver;
use Padosoft\LaravelFlowAI\Tests\Unit\Nodes\Support\RecordingUsageMeter;
use ReflectionClass;
use RuntimeException;

/**
 * laravel-flow 3.2 embedded mode: a node that talks to a model or an MCP
 * server must declare external effects, so the call never runs inside the
 * store or host transaction. Owned mode stays the 3.1 behaviour.
 */
final class EmbeddedExternalEffectsTest extends TestCase
{
    private TransactionWatchingStructuredClient $client;

    private RecordingResolver $resolver;

    private RecordingUsageMeter $meter;

    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.persistence.tenant_key', 'org_id');
        $app['config']->set('laravel-flow.default_storage', 'testing');
        $app['config']->set('laravel-flow.context_resolver', TenantContextResolver::class);
        $app['config']->set('queue.default', 'sync');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../../vendor/padosoft/laravel-flow/database/migrations');

        $this->client = new TransactionWatchingStructuredClient([
            new LlmResult(true, ['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 1.0], null, 2, 3, 'small', 'fake', 4),
        ]);
        $this->resolver = new RecordingResolver($this->client);
        $this->meter = new RecordingUsageMeter;
        $this->app->instance(LlmClientResolver::class, $this->resolver);
        $this->app->instance(AiUsageMeter::class, $this->meter);

        $stamp = new ArrayTenantStamp('org_id');
        $stamp->setTenantId('acme');
        $this->app->instance(TenantStamp::class, $stamp);
        $this->app->forgetInstance(FlowStore::class);
        $this->app->forgetInstance(FlowEngine::class);
    }

    public function test_every_outbound_ai_node_declares_external_effects_and_no_retry_backoff(): void
    {
        $handlers = [
            AiDecideNode::class,
            AiWriteNode::class,
            AiSummarizeNode::class,
            AiAnalyzeNode::class,
            LlmPromptNode::class,
            McpClientNode::class,
            BoundedAgentNode::class,
        ];

        foreach ($handlers as $handler) {
            $this->assertContains(
                DeclaresExternalEffects::class,
                class_implements($handler) ?: [],
                "[{$handler}] calls a model or a remote server and must declare external effects.",
            );
            $this->assertTrue(class_exists(Retry::class), 'Retry must resolve to the executor attribute, otherwise this assertion is vacuous.');
            $this->assertSame(
                [],
                (new ReflectionClass($handler))->getAttributes(Retry::class),
                "[{$handler}] must not declare #[Retry]: a backoff greater than zero is refused while the host transaction is open.",
            );
        }
    }

    public function test_embedded_ai_decide_calls_the_model_outside_the_store_transaction(): void
    {
        $result = $this->engine()->runGraph($this->decideGraph(), ['org_id' => 'acme']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame([0], $this->client->transactionLevels);
        $this->assertNotSame('', $this->resolver->contexts[0]['idempotency_key'] ?? '');
        $this->assertSame('acme', $this->resolver->contexts[0]['tenant'] ?? null);
        $this->assertSame('acme', $this->resolver->contexts[0]['org_id'] ?? null);
        $this->assertSame($this->resolver->contexts[0], $this->meter->records[0]['context']);
        $this->assertSame('acme', DB::table('flow_runs')->value('org_id'));
    }

    public function test_embedded_ai_decide_is_refused_while_the_host_transaction_is_open(): void
    {
        try {
            DB::connection('testing')->transaction(function (): void {
                $this->engine()->runGraph($this->decideGraph(), ['org_id' => 'acme']);
            });
            $this->fail('Expected the open host transaction to refuse the model call.');
        } catch (FlowExecutionException $e) {
            $this->assertStringContainsString('host transaction is open', $e->getMessage());
        }

        $this->assertSame([], $this->client->transactionLevels);
        $this->assertSame([], $this->resolver->contexts);
    }

    public function test_embedded_llm_prompt_calls_the_model_outside_the_store_transaction(): void
    {
        $driver = new TransactionWatchingCompletionClient([
            new LlmResponse(content: '{"ok":true}', model: 'claude-x', promptTokens: 1, completionTokens: 1),
        ]);
        $this->app->instance(CompletionClient::class, $driver);
        $this->app->forgetInstance(FlowEngine::class);

        $graph = new GraphDefinition(
            [new GraphNode('llm', 'ai.llm.prompt', ['template' => 'Say ok', 'model' => 'claude-x'])],
            [],
        );

        $result = $this->engine()->runGraph($graph, ['org_id' => 'acme']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame([0], $driver->transactionLevels);
    }

    public function test_embedded_mcp_tool_calls_the_server_outside_the_store_transaction(): void
    {
        $transport = new FakeMcpTransport;
        $transport->queueResult('initialize', []);
        $transport->queueResult('tools/call', ['content' => [['type' => 'text', 'text' => '8']], 'isError' => false]);
        $factory = new TransactionWatchingMcpTransportFactory(new FakeMcpTransportFactory($transport));
        $this->app->instance(McpTransportFactory::class, $factory);
        $this->app->forgetInstance(McpClientNode::class);
        $this->app->forgetInstance(FlowEngine::class);

        $graph = new GraphDefinition(
            [new GraphNode('mcp', 'ai.mcp.tool', [
                'command' => 'npx',
                'args' => ['-y', 'calculator-mcp-server'],
                'tool' => 'add',
                'arguments' => ['a' => 5, 'b' => 3],
            ])],
            [],
        );

        $result = $this->engine()->runGraph($graph, ['org_id' => 'acme']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertNotSame([], $factory->transactionLevels);
        $this->assertSame([0], array_values(array_unique($factory->transactionLevels)));
    }

    public function test_owned_mode_still_runs_ai_decide_without_embedded_refusals(): void
    {
        config(['laravel-flow.persistence.mode' => 'owned']);
        $this->app->forgetInstance(FlowEngine::class);

        $result = $this->engine()->runGraph(
            $this->decideGraph(),
            ['org_id' => 'acme'],
            FlowExecutionOptions::make(idempotencyKey: 'owned-1'),
        );

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertCount(1, $this->client->transactionLevels);
        $this->assertSame('acme', $this->resolver->contexts[0]['tenant'] ?? null);
        $this->assertNotSame('', $this->resolver->contexts[0]['idempotency_key'] ?? '');
    }

    public function test_schema_repair_retry_does_not_sleep(): void
    {
        $driver = new FakeDriver([
            new LlmResponse(content: 'not-json', model: 'claude-x', promptTokens: 1, completionTokens: 1),
            new LlmResponse(content: '{"ok":true}', model: 'claude-x', promptTokens: 1, completionTokens: 1),
        ]);
        $started = hrtime(true);
        $result = (new LlmPromptNode($driver))->execute(
            new NodeContext('run-1', 'def', 'llm', ['template' => 'x', 'model' => 'claude-x']),
        );
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        $this->assertTrue($result->success);
        $this->assertCount(2, $driver->requests());
        $this->assertLessThan(500, $elapsedMs, 'schema-repair retries must not sleep');
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    private function decideGraph(): GraphDefinition
    {
        return new GraphDefinition(
            [new GraphNode('decide', 'ai.decide', ['prompt' => 'Approvare?'])],
            [],
        );
    }
}

/**
 * @internal
 */
final class TenantContextResolver implements ExecutionContextResolver
{
    public function capture(): array
    {
        return ['tenant' => 'acme', 'org_id' => 'acme'];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        $stamp = app(TenantStamp::class);

        if ($stamp instanceof ArrayTenantStamp) {
            $tenant = $context['org_id'] ?? $context['tenant'] ?? null;
            $stamp->setTenantId(is_string($tenant) ? $tenant : null);
        }

        return $callback();
    }
}

/**
 * @internal
 */
final class TransactionWatchingStructuredClient implements LlmClient
{
    /** @var list<int> */
    public array $transactionLevels = [];

    /**
     * @param  list<LlmResult>  $script
     */
    public function __construct(private array $script) {}

    public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult
    {
        $this->transactionLevels[] = DB::connection('testing')->transactionLevel();

        $next = array_shift($this->script);

        if ($next === null) {
            throw new RuntimeException('TransactionWatchingStructuredClient has no more scripted results.');
        }

        return $next;
    }
}

/**
 * @internal
 */
final class TransactionWatchingCompletionClient implements CompletionClient
{
    /** @var list<int> */
    public array $transactionLevels = [];

    /**
     * @param  list<LlmResponse>  $script
     */
    public function __construct(private array $script) {}

    public function complete(LlmRequest $request): LlmResponse
    {
        $this->transactionLevels[] = DB::connection('testing')->transactionLevel();

        $next = array_shift($this->script);

        if ($next === null) {
            throw new RuntimeException('TransactionWatchingCompletionClient has no more canned responses queued.');
        }

        return $next;
    }
}

/**
 * @internal
 */
final class TransactionWatchingMcpTransportFactory implements McpTransportFactory
{
    /** @var list<int> */
    public array $transactionLevels = [];

    public function __construct(private readonly FakeMcpTransportFactory $inner) {}

    public function stdio(string $command, array $args, array $env = []): McpTransport
    {
        $this->transactionLevels[] = DB::connection('testing')->transactionLevel();

        return new TransactionWatchingMcpTransport($this->inner->stdio($command, $args, $env), $this);
    }
}

/**
 * @internal
 */
final class TransactionWatchingMcpTransport implements McpTransport
{
    public function __construct(
        private readonly McpTransport $inner,
        private readonly TransactionWatchingMcpTransportFactory $factory,
    ) {}

    public function request(string $method, array $params = []): array
    {
        $this->factory->transactionLevels[] = DB::connection('testing')->transactionLevel();

        return $this->inner->request($method, $params);
    }

    public function notify(string $method, array $params = []): void
    {
        $this->factory->transactionLevels[] = DB::connection('testing')->transactionLevel();
        $this->inner->notify($method, $params);
    }

    public function close(): void
    {
        $this->inner->close();
    }
}
