<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Llm;

use Padosoft\LaravelFlowAI\Contracts\LlmClient;
use Padosoft\LaravelFlowAI\LlmResult;
use RuntimeException;
use Throwable;

/**
 * Deterministic, no-network structured {@see LlmClient} for tests. Each
 * call consumes the next scripted entry: an {@see LlmResult} is returned, a
 * {@see Throwable} is thrown. Every call is recorded for assertions.
 *
 * @api
 */
final class FakeStructuredClient implements LlmClient
{
    /** @var list<LlmResult|Throwable> */
    private array $script;

    /** @var list<array{instructions: string, prompt: string, schema: array<string, mixed>, timeout: int, economico: bool}> */
    private array $calls = [];

    /**
     * @param  list<LlmResult|Throwable>  $script
     */
    public function __construct(array $script = [])
    {
        $this->script = $script;
    }

    public function structured(string $instructions, string $prompt, array $schema, int $timeoutSeconds, bool $economico = true): LlmResult
    {
        $this->calls[] = [
            'instructions' => $instructions,
            'prompt' => $prompt,
            'schema' => $schema,
            'timeout' => $timeoutSeconds,
            'economico' => $economico,
        ];

        $next = array_shift($this->script);

        if ($next === null) {
            throw new RuntimeException('FakeStructuredClient has no more scripted results.');
        }

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<array{instructions: string, prompt: string, schema: array<string, mixed>, timeout: int, economico: bool}>
     */
    public function calls(): array
    {
        return $this->calls;
    }
}
