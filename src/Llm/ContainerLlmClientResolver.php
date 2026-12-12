<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Llm;

use Illuminate\Contracts\Container\Container;
use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\Llm\Exceptions\LlmClientUnavailableException;

/**
 * Default resolver: one client for every context, the container's
 * {@see LlmClient} binding (set it directly, or through
 * `laravel-flow-ai.structured.client`). A multi-tenant host binds its own
 * {@see LlmClientResolver} instead.
 *
 * @api
 */
final class ContainerLlmClientResolver implements LlmClientResolver
{
    public function __construct(private readonly Container $container) {}

    public function resolve(array $context): LlmClient
    {
        if (! $this->container->bound(LlmClient::class)) {
            throw new LlmClientUnavailableException(
                'No structured LlmClient is bound: set laravel-flow-ai.structured.client or bind '.LlmClient::class.'.',
            );
        }

        return $this->container->make(LlmClient::class);
    }
}
