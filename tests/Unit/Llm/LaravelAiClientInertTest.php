<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Llm;

use Laravel\Ai\Contracts\Agent;
use Orchestra\Testbench\TestCase;
use Padosoft\LaravelFlow\LaravelFlowServiceProvider;
use Padosoft\LaravelFlowAI\LaravelFlowAIServiceProvider;
use Padosoft\LaravelFlowAI\Llm\LaravelAiClient;
use Padosoft\LaravelFlowAI\Nodes\AiDecideNode;
use Padosoft\LaravelFlowAI\Nodes\AiSummarizeNode;
use Padosoft\LaravelFlowAI\Nodes\AiWriteNode;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class LaravelAiClientInertTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [LaravelFlowServiceProvider::class, LaravelFlowAIServiceProvider::class];
    }

    #[RunInSeparateProcess]
    public function test_class_is_inert_without_laravel_ai_installed(): void
    {
        // Booting the package and building every AI node must never load
        // the laravel/ai driver (or the SDK): a host without laravel/ai
        // installed must not be broken by its presence in this package.
        $this->app->make(AiDecideNode::class);
        $this->app->make(AiWriteNode::class);
        $this->app->make(AiSummarizeNode::class);

        self::assertFalse(class_exists(LaravelAiClient::class, false));
        self::assertFalse(interface_exists(Agent::class, false));
        self::assertNull(config('laravel-flow-ai.structured.client'));
    }
}
