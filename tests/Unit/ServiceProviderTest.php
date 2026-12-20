<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit;

use Illuminate\Support\Arr;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\CompletionClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\Guardrails\GuardedLlmClient;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\ContainerLlmClientResolver;
use Padosoft\LaravelFlowAI\Llm\FakeStructuredClient;
use Padosoft\LaravelFlowAI\Support\UnlimitedUsageMeter;

final class ServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        // Core's provider is required too: LlmPromptNode auto-resolves core's
        // PayloadRedactor via the container, and a real deployment always has
        // both providers registered together (this package requires core).
        return [LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    public function test_provider_is_loaded(): void
    {
        $this->assertTrue($this->app->providerIsLoaded(LaravelFlowAIServiceProvider::class));
    }

    public function test_config_is_merged(): void
    {
        $this->assertSame(
            'https://api.anthropic.com/v1/messages',
            config('laravel-flow-ai.anthropic.base_url'),
        );
    }

    public function test_llm_client_resolves_to_a_guarded_client_by_default(): void
    {
        // F-PR3: the binding shape changed from the raw AnthropicDriver to a
        // GuardedLlmClient wrapping it, so every real consumer gets policy
        // enforcement transparently. See GuardedLlmClientTest for behavior.
        $this->assertInstanceOf(GuardedLlmClient::class, $this->app->make(CompletionClient::class));
    }

    public function test_llm_client_is_a_singleton(): void
    {
        $this->assertSame($this->app->make(CompletionClient::class), $this->app->make(CompletionClient::class));
    }

    public function test_structured_defaults_are_bound(): void
    {
        $this->assertInstanceOf(ContainerLlmClientResolver::class, $this->app->make(LlmClientResolver::class));
        $this->assertInstanceOf(UnlimitedUsageMeter::class, $this->app->make(AiUsageMeter::class));
        $this->assertFalse($this->app->bound(LlmClient::class));
    }

    public function test_configured_structured_client_is_bound(): void
    {
        config(['laravel-flow-ai.structured.client' => FakeStructuredClient::class]);
        $this->refreshProvider();

        $this->assertInstanceOf(FakeStructuredClient::class, $this->app->make(LlmClientResolver::class)->resolve([]));
    }

    public function test_published_config_declares_every_structured_key(): void
    {
        foreach ([
            'structured.client', 'structured.resolver', 'structured.usage_meter', 'structured.provider',
            'structured.models.economico', 'structured.models.principale', 'structured.queue',
            'decide.max_prompt_chars', 'decide.default_timeout_seconds', 'decide.max_timeout_seconds', 'decide.instructions',
            'write.max_prompt_chars', 'write.default_max_chars', 'write.timeout_seconds', 'write.instructions',
            'summarize.default_max_chars', 'summarize.timeout_seconds', 'summarize.instructions',
            'analyze.max_prompt_chars', 'analyze.default_timeout', 'analyze.max_timeout_seconds', 'analyze.max_properties', 'analyze.instructions',
        ] as $key) {
            $this->assertTrue(Arr::has(config('laravel-flow-ai'), $key), "laravel-flow-ai.{$key} is missing");
        }

        $this->assertSame(1000, config('laravel-flow-ai.decide.max_prompt_chars'));
        $this->assertSame(20, config('laravel-flow-ai.decide.default_timeout_seconds'));
        $this->assertSame(12, config('laravel-flow-ai.analyze.max_properties'));
        $this->assertSame(1000, config('laravel-flow-ai.write.default_max_chars'));
        $this->assertSame(30, config('laravel-flow-ai.write.timeout_seconds'));
    }

    private function refreshProvider(): void
    {
        (new LaravelFlowAIServiceProvider($this->app))->register();
    }
}
