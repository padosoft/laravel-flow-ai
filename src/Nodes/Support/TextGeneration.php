<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Nodes\Support;

use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlowAI\LlmResult;
use Padosoft\LaravelFlowAI\Nodes\Exceptions\AiWriteFailedException;

/**
 * Shared body of the text-producing nodes: one structured call whose answer
 * is `{testo: string}`, cut to `max_chars` characters (multibyte-safe) and
 * returned on the `out` port. Any failure fails the node with
 * {@see AiWriteFailedException} carrying the code.
 *
 * @internal
 */
final class TextGeneration
{
    public function __construct(private readonly StructuredCall $call) {}

    /**
     * @return array<string, mixed>
     */
    public static function schema(int $maxChars): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['testo'],
            'properties' => [
                'testo' => ['type' => 'string', 'maxLength' => $maxChars],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     *
     * @throws NodeInputValidationException
     */
    public static function maxChars(NodeContext $context, array $config): int
    {
        $maxChars = $context->inputs['max_chars'] ?? PromptInputs::intOption($config, 'default_max_chars', 1000);

        if (! is_int($maxChars) || $maxChars < 1) {
            throw new NodeInputValidationException(['max_chars' => ['must be a positive integer']]);
        }

        return $maxChars;
    }

    public function generate(NodeContext $context, string $instructions, string $prompt, int $maxChars, int $timeoutSeconds): NodeResult
    {
        $result = $this->call->run(
            StructuredCall::contextFor($context),
            $instructions,
            $prompt,
            self::schema($maxChars),
            $timeoutSeconds,
            true,
        );

        if (! $result->ok) {
            return NodeResult::failed(new AiWriteFailedException((string) $result->error));
        }

        $text = $result->data['testo'] ?? null;

        if (! is_string($text)) {
            return NodeResult::failed(new AiWriteFailedException(LlmResult::ERROR_INVALID_RESPONSE));
        }

        return NodeResult::success(
            ['out' => ['testo' => mb_substr(trim($text), 0, $maxChars)]],
            StructuredCall::businessImpact($result),
        );
    }
}
