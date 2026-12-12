<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Contract;

use Orchestra\Testbench\TestCase as TestbenchTestCase;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlow\Node\NodeRegistry;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\CompletionClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\LlmRequest;
use Padosoft\LaravelFlowAI\Llm\LlmResponse;
use Padosoft\LaravelFlowAI\LlmResult;
use ReflectionClass;
use ReflectionNamedType;

/**
 * Pins the provider-agnostic LLM client surface (`@api`, local to this
 * package — unlike `FlowTrigger`, nothing outside `laravel-flow-ai`
 * implements or consumes this contract, so it is not defined in core). Any
 * future breaking change to this shape must update this test in the same
 * commit, per this program's `@api`-stability discipline.
 */
final class LlmClientContractTest extends TestbenchTestCase
{
    public function test_completion_client_contract_shape(): void
    {
        $reflection = new ReflectionClass(CompletionClient::class);
        self::assertTrue($reflection->isInterface());
        self::assertTrue($reflection->hasMethod('complete'));

        $method = $reflection->getMethod('complete');
        self::assertCount(1, $method->getParameters());
        self::assertSame(LlmRequest::class, self::typeName($method->getParameters()[0]->getType()));
        self::assertSame(LlmResponse::class, self::typeName($method->getReturnType()));
    }

    public function test_llm_request_shape(): void
    {
        $reflection = new ReflectionClass(LlmRequest::class);

        foreach (['prompt', 'model', 'systemPrompt', 'temperature', 'maxTokens', 'responseSchema'] as $property) {
            self::assertTrue($reflection->hasProperty($property), $property);
        }

        $request = new LlmRequest(prompt: 'hello', model: 'claude-x');
        self::assertSame('hello', $request->prompt);
        self::assertSame('claude-x', $request->model);
        self::assertNull($request->systemPrompt);
        self::assertSame(1.0, $request->temperature);
        self::assertSame(1024, $request->maxTokens);
        self::assertNull($request->responseSchema);
    }

    public function test_llm_response_shape(): void
    {
        $reflection = new ReflectionClass(LlmResponse::class);

        foreach (['content', 'model', 'promptTokens', 'completionTokens', 'stopReason'] as $property) {
            self::assertTrue($reflection->hasProperty($property), $property);
        }

        self::assertTrue($reflection->hasMethod('totalTokens'));

        $response = new LlmResponse(content: 'hi', model: 'claude-x', promptTokens: 3, completionTokens: 5);
        self::assertSame(8, $response->totalTokens());
    }

    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    /**
     * CONTRATTI-PACCHETTI.md §3 and its precisions, pinned by reflection.
     */
    public function test_ai_v2_surface_matches_the_contract(): void
    {
        $resolve = (new ReflectionClass(LlmClientResolver::class))->getMethod('resolve');
        self::assertTrue((new ReflectionClass(LlmClientResolver::class))->isInterface());
        self::assertSame(['context'], array_map(static fn ($p) => $p->getName(), $resolve->getParameters()));
        self::assertSame('array', self::typeName($resolve->getParameters()[0]->getType()));
        self::assertSame(LlmClient::class, self::typeName($resolve->getReturnType()));

        $structured = (new ReflectionClass(LlmClient::class))->getMethod('structured');
        self::assertTrue((new ReflectionClass(LlmClient::class))->isInterface());
        self::assertSame(
            ['instructions' => 'string', 'prompt' => 'string', 'schema' => 'array', 'timeoutSeconds' => 'int', 'economico' => 'bool'],
            array_combine(
                array_map(static fn ($p) => $p->getName(), $structured->getParameters()),
                array_map(static fn ($p) => self::typeName($p->getType()), $structured->getParameters()),
            ),
        );
        self::assertTrue($structured->getParameters()[4]->isDefaultValueAvailable());
        self::assertTrue($structured->getParameters()[4]->getDefaultValue());
        self::assertSame(LlmResult::class, self::typeName($structured->getReturnType()));

        $result = new ReflectionClass(LlmResult::class);
        self::assertTrue($result->isFinal());
        self::assertTrue($result->isReadOnly());
        self::assertSame(
            ['ok', 'data', 'error', 'inputTokens', 'outputTokens', 'model', 'provider', 'latencyMs'],
            array_map(static fn ($p) => $p->getName(), $result->getConstructor()?->getParameters() ?? []),
        );

        $meter = new ReflectionClass(AiUsageMeter::class);
        self::assertSame('bool', self::typeName($meter->getMethod('allow')->getReturnType()));
        self::assertSame(LlmResult::class, self::typeName($meter->getMethod('record')->getParameters()[1]->getType()));

        $registry = $this->app->make(NodeRegistry::class);
        $ports = static fn (array $list): array => array_map(static fn ($port) => $port->key, $list);

        self::assertSame(['si', 'no', 'non_deciso'], $ports($registry->get('ai.decide')->outputs));
        self::assertSame(['prompt', 'fields', 'timeout', 'model'], array_slice($ports($registry->get('ai.decide')->inputs), 0, 4));
        self::assertSame(['prompt', 'fields', 'max_chars'], array_slice($ports($registry->get('ai.scrivi')->inputs), 0, 3));
        self::assertSame(['fields', 'max_chars'], array_slice($ports($registry->get('ai.riassumi')->inputs), 0, 2));
        self::assertSame(['out'], $ports($registry->get('ai.scrivi')->outputs));
        self::assertSame(['out'], $ports($registry->get('ai.riassumi')->outputs));
    }

    private static function typeName(?\ReflectionType $type): ?string
    {
        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }
}
