<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Nodes\Support;

use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlowAI\Contracts\AiUsageMeter;
use Padosoft\LaravelFlowAI\Contracts\LlmClientResolver;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Support\AiContext;
use Throwable;

/**
 * The quota → resolve → call → record sequence shared by the structured AI
 * nodes. Never throws for anything the host or provider does: every problem
 * comes back as an {@see LlmResult} with `ok: false` and one of the codes
 * `quota`, `unavailable`, `timeout`, `invalid_response`, `provider_error`.
 * `record()` is called exactly once for every call actually made (also when
 * the client threw), never when no call was made; an exception from
 * `record()` is swallowed. An error code outside the documented set
 * becomes `provider_error`.
 *
 * @internal
 */
final class StructuredCall
{
    public const ERROR_QUOTA = 'quota';

    private const KNOWN_ERRORS = [
        LlmResult::ERROR_TIMEOUT,
        LlmResult::ERROR_INVALID_RESPONSE,
        LlmResult::ERROR_PROVIDER,
        LlmResult::ERROR_UNAVAILABLE,
    ];

    public function __construct(
        private readonly LlmClientResolver $resolver,
        private readonly AiUsageMeter $meter,
    ) {}

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $aiContext
     */
    public function run(array $aiContext, string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico): LlmResult
    {
        try {
            if (! $this->meter->allow($aiContext)) {
                return self::failure(self::ERROR_QUOTA);
            }
        } catch (Throwable) {
            return self::failure(LlmResult::ERROR_UNAVAILABLE);
        }

        try {
            $client = $this->resolver->resolve($aiContext);
        } catch (Throwable) {
            return self::failure(LlmResult::ERROR_UNAVAILABLE);
        }

        $startedAt = hrtime(true);

        try {
            $result = $client->structured($instructions, $prompt, $schema, $timeoutSeconds, $economico);
        } catch (Throwable) {
            $result = new LlmResult(false, null, LlmResult::ERROR_PROVIDER, 0, 0, '', '', (int) ((hrtime(true) - $startedAt) / 1_000_000));
        }

        try {
            $this->meter->record($aiContext, $result);
        } catch (Throwable) {
            // Accounting is the host's job and must not change the outcome:
            // a meter that cannot write (DB down) leaves the answer as it is.
        }

        if (! $result->ok) {
            // Only the documented codes leave this class: a custom client's
            // free-form error text could carry internals into a persisted
            // node output.
            return in_array($result->error, self::KNOWN_ERRORS, true)
                ? $result
                : new LlmResult(false, null, LlmResult::ERROR_PROVIDER, $result->inputTokens, $result->outputTokens, $result->model, $result->provider, $result->latencyMs);
        }

        if ($result->data === null) {
            return new LlmResult(false, null, LlmResult::ERROR_INVALID_RESPONSE, $result->inputTokens, $result->outputTokens, $result->model, $result->provider, $result->latencyMs);
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public static function contextFor(NodeContext $context): array
    {
        return AiContext::from($context);
    }

    public static function failure(string $code): LlmResult
    {
        return new LlmResult(false, null, $code, 0, 0, '');
    }

    /**
     * @return array{model: string, input_tokens: int, output_tokens: int}
     */
    public static function businessImpact(LlmResult $result): array
    {
        return [
            'model' => $result->model,
            'input_tokens' => $result->inputTokens,
            'output_tokens' => $result->outputTokens,
        ];
    }
}
