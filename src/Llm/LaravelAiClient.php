<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Llm;

use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\LlmResult;
use Throwable;

/**
 * Reference structured {@see LlmClient} on the official `laravel/ai` 1.x SDK
 * (optional dependency: install `laravel/ai` and bind this class, e.g. with
 * `laravel-flow-ai.structured.client`). Every provider the SDK supports,
 * with its failover, events and fakes.
 *
 * The JSON Schema is enforced by the provider (SDK structured output), not
 * only described in the prompt. The provider timeout is `$timeoutSeconds`.
 * Never throws: a timeout becomes `timeout`, an unrepresentable schema or
 * any other failure `provider_error`. Whether the data matches the schema
 * is checked by the node (`invalid_response`).
 *
 * @api
 */
final class LaravelAiClient implements LlmClient
{
    /**
     * @param  string|null  $provider  a `laravel/ai` provider name; null = `ai.default`
     * @param  string|null  $modelEconomico  null = the provider's cheapest text model
     * @param  string|null  $modelPrincipale  null = the provider's default text model
     */
    public function __construct(
        private readonly ?string $provider = null,
        private readonly ?string $modelEconomico = null,
        private readonly ?string $modelPrincipale = null,
    ) {}

    public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult
    {
        $model = $economico ? $this->modelEconomico : $this->modelPrincipale;
        $startedAt = hrtime(true);

        try {
            $agent = new LaravelAiStructuredAgent($instructions, $schema, $economico);
        } catch (Throwable) {
            return $this->failure(LlmResult::ERROR_PROVIDER, $model, $startedAt);
        }

        try {
            $response = $agent->prompt($prompt, provider: $this->provider, model: $model, timeout: max(1, $timeoutSeconds));
        } catch (Throwable $exception) {
            return $this->failure(self::isTimeout($exception) ? LlmResult::ERROR_TIMEOUT : LlmResult::ERROR_PROVIDER, $model, $startedAt);
        }

        $answeredModel = $response->meta->model ?? $model ?? '';
        $provider = $response->meta->provider ?? $this->provider ?? '';

        return new LlmResult(
            ok: true,
            data: $response->toArray(),
            error: null,
            inputTokens: $response->usage->inputTokens,
            outputTokens: $response->usage->outputTokens,
            model: $answeredModel,
            provider: $provider,
            latencyMs: self::elapsedMs($startedAt),
        );
    }

    private function failure(string $error, ?string $model, int|float $startedAt): LlmResult
    {
        return new LlmResult(false, null, $error, 0, 0, $model ?? '', $this->provider ?? '', self::elapsedMs($startedAt));
    }

    /**
     * The SDK wraps an HTTP client timeout (cURL error 28) in a provider
     * connection exception; look through the whole chain.
     */
    private static function isTimeout(Throwable $exception): bool
    {
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            if (preg_match('/timed? ?out|timeout|cURL error 28/i', $e->getMessage()) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function elapsedMs(int|float $startedAt): int
    {
        return (int) ((hrtime(true) - $startedAt) / 1_000_000);
    }
}
