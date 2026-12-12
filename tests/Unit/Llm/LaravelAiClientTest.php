<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\LaravelAiClient;
use Padosoft\LaravelFlowAI\Llm\LaravelAiStructuredAgent;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use RuntimeException;

/**
 * Runs the real laravel/ai 1.x agent pipeline against the SDK's own fake
 * gateway: no network, no provider key.
 */
final class LaravelAiClientTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('ai.default', 'openai');
        $app['config']->set('ai.providers.openai', ['driver' => 'openai', 'key' => 'test-key']);
    }

    public function test_structured_response_maps_to_llm_result(): void
    {
        LaravelAiStructuredAgent::fake([['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.8]]);

        $client = new LaravelAiClient(provider: 'openai', modelEconomico: 'small-model', modelPrincipale: 'big-model');
        $result = $client->structured('Decide.', 'Approve?', AiDecideNode::schema(), 20);

        self::assertInstanceOf(LlmClient::class, $client);
        self::assertTrue($result->ok);
        self::assertSame(['decisione' => 'si', 'motivo' => 'ok', 'confidenza' => 0.8], $result->data);
        self::assertNull($result->error);
        self::assertSame('small-model', $result->model);
        self::assertSame('openai', $result->provider);
        self::assertGreaterThanOrEqual(0, $result->inputTokens);
        self::assertGreaterThanOrEqual(0, $result->latencyMs);
    }

    public function test_principale_uses_the_main_model(): void
    {
        LaravelAiStructuredAgent::fake([['testo' => 'ciao']]);

        $result = (new LaravelAiClient('openai', 'small-model', 'big-model'))
            ->structured('Write.', 'Hi', ['type' => 'object', 'required' => ['testo'], 'properties' => ['testo' => ['type' => 'string']]], 20, false);

        self::assertSame('big-model', $result->model);
    }

    public function test_without_configured_models_economico_uses_the_providers_cheapest_model(): void
    {
        LaravelAiStructuredAgent::fake([['testo' => 'a'], ['testo' => 'b']]);
        $client = new LaravelAiClient('openai');
        $schema = ['type' => 'object', 'properties' => ['testo' => ['type' => 'string']]];

        $cheap = $client->structured('Write.', 'Hi', $schema, 20);
        $main = $client->structured('Write.', 'Hi', $schema, 20, false);

        self::assertNotSame('', $cheap->model);
        self::assertNotSame($cheap->model, $main->model);
    }

    public function test_the_json_schema_reaches_the_sdk_as_typed_properties(): void
    {
        $agent = new LaravelAiStructuredAgent('Decide.', AiDecideNode::schema(), true);
        $types = $agent->schema(new JsonSchemaTypeFactory);

        self::assertSame(['decisione', 'motivo', 'confidenza'], array_keys($types));
        self::assertEquals(['type' => 'string', 'enum' => ['si', 'no']], $types['decisione']->toArray());
        self::assertEquals(['type' => 'number', 'minimum' => 0, 'maximum' => 1], $types['confidenza']->toArray());
    }

    public function test_timeout_maps_to_timeout_error(): void
    {
        LaravelAiStructuredAgent::fake(fn () => throw ProviderConnectionException::forProvider(
            'openai', 0, new ConnectionException('cURL error 28: Operation timed out after 20001 milliseconds'),
        ));

        $result = (new LaravelAiClient('openai', 'small-model'))->structured('Decide.', 'Approve?', AiDecideNode::schema(), 20);

        self::assertFalse($result->ok);
        self::assertSame(LlmResult::ERROR_TIMEOUT, $result->error);
        self::assertNull($result->data);
        self::assertSame('small-model', $result->model);
    }

    public function test_other_exception_maps_to_provider_error(): void
    {
        LaravelAiStructuredAgent::fake(fn () => throw new RuntimeException('invalid api key'));

        $result = (new LaravelAiClient('openai'))->structured('Decide.', 'Approve?', AiDecideNode::schema(), 20);

        self::assertSame(LlmResult::ERROR_PROVIDER, $result->error);
    }

    public function test_unsupported_schema_maps_to_provider_error_without_calling(): void
    {
        LaravelAiStructuredAgent::fake(fn () => throw new RuntimeException('must not be called'));

        $result = (new LaravelAiClient('openai'))->structured('x', 'y', ['type' => 'object', 'properties' => ['a' => ['type' => 'null']]], 20);

        self::assertSame(LlmResult::ERROR_PROVIDER, $result->error);
        LaravelAiStructuredAgent::assertNeverPrompted();
    }

    public function test_configured_as_the_structured_client_it_reads_provider_and_models(): void
    {
        config([
            'laravel-flow-ai.structured.client' => LaravelAiClient::class,
            'laravel-flow-ai.structured.provider' => 'openai',
            'laravel-flow-ai.structured.models.economico' => 'cfg-small',
            'laravel-flow-ai.structured.models.principale' => 'cfg-big',
        ]);
        (new LaravelFlowAIServiceProvider($this->app))->register();
        LaravelAiStructuredAgent::fake([['testo' => 'a'], ['testo' => 'b']]);

        $client = $this->app->make(LlmClientResolver::class)->resolve(['tenant' => 'acme']);
        $schema = ['type' => 'object', 'properties' => ['testo' => ['type' => 'string']]];

        self::assertInstanceOf(LaravelAiClient::class, $client);
        self::assertSame('cfg-small', $client->structured('w', 'p', $schema, 5)->model);
        self::assertSame('cfg-big', $client->structured('w', 'p', $schema, 5, false)->model);
    }
}
