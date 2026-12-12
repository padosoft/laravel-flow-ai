<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Contracts;

use Padosoft\LaravelFlowAI\LlmResult;

/**
 * Structured-output LLM call: the model answers with data matching a JSON
 * Schema, never free text. Used by the decision and writing nodes
 * (`ai.decide`, `ai.scrivi`, `ai.riassumi`); the free-text completion
 * contract used by the prompt/agent nodes is {@see CompletionClient}.
 *
 * Implementations MUST NOT throw for provider-side problems: a timeout, a
 * provider error or an answer that does not match the schema are returned as
 * `LlmResult(ok: false, error: <code>)` with one of the `LlmResult::ERROR_*`
 * codes. Nodes still treat a thrown exception as a failure, defensively.
 *
 * `$schema` is a plain JSON Schema array (`type`, `properties`, `required`,
 * `enum`, `minimum`/`maximum`, `maxLength`, …); converting it to whatever
 * the underlying SDK expects is the driver's job. `$economico` picks the
 * cheaper configured model (true, the default) or the main one (false).
 *
 * @api
 */
interface LlmClient
{
    /**
     * @param  array<string, mixed>  $schema  JSON schema of the output
     */
    public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult;
}
