<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Nodes\Support;

use Illuminate\Support\Arr;
use Padosoft\LaravelFlow\Node\Exceptions\NodeInputValidationException;
use Padosoft\LaravelFlow\Node\NodeContext;

/**
 * Reads and validates the inputs the structured AI nodes share (`prompt`,
 * `fields`, `in`) and renders the declared fields as `path: value` lines.
 * Only the fields the author listed reach the model: nothing else from the
 * run input is ever sent. Values arrive as the host passed them — any
 * pseudonymisation is the host's job, before the run starts.
 *
 * @internal
 */
final class PromptInputs
{
    /**
     * @return list<string>
     *
     * @throws NodeInputValidationException
     */
    public static function fields(NodeContext $context): array
    {
        $fields = $context->inputs['fields'] ?? [];

        if (! is_array($fields) || ! array_is_list($fields)) {
            throw new NodeInputValidationException(['fields' => ['must be a list of field paths']]);
        }

        $paths = [];

        foreach ($fields as $field) {
            if (! is_string($field) || trim($field) === '') {
                throw new NodeInputValidationException(['fields' => ['every field must be a non-empty string path']]);
            }

            $paths[] = $field;
        }

        return $paths;
    }

    /**
     * @throws NodeInputValidationException
     */
    public static function prompt(NodeContext $context, int $maxChars, bool $required = true): string
    {
        $prompt = $context->inputs['prompt'] ?? '';

        if (! is_string($prompt)) {
            throw new NodeInputValidationException(['prompt' => ['must be a string']]);
        }

        $prompt = trim($prompt);

        if ($required && $prompt === '') {
            throw new NodeInputValidationException(['prompt' => ['must not be empty']]);
        }

        if (mb_strlen($prompt) > $maxChars) {
            throw new NodeInputValidationException(['prompt' => ["must be at most {$maxChars} characters"]]);
        }

        return $prompt;
    }

    /**
     * @param  list<string>  $fields
     */
    public static function renderFields(NodeContext $context, array $fields): string
    {
        $source = is_array($context->inputs['in'] ?? null) ? $context->inputs['in'] : $context->runInput;
        $lines = [];

        foreach ($fields as $field) {
            $lines[] = $field.': '.self::scalar(Arr::get($source, $field));
        }

        return implode("\n", $lines);
    }

    private static function scalar(mixed $value): string
    {
        if (is_string($value)) {
            return str_replace(["\r", "\n"], ' ', $value);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function intOption(array $config, string $key, int $default): int
    {
        return is_numeric($config[$key] ?? null) ? (int) $config[$key] : $default;
    }
}
