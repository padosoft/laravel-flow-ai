<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Llm;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchema as JsonSchemaFactory;
use Illuminate\JsonSchema\Types\Type;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Providers\TextProvider;
use Laravel\Ai\Promptable;

/**
 * A throwaway `laravel/ai` 1.x agent for one {@see LaravelAiClient} call:
 * the caller's instructions, the caller's JSON Schema as provider-enforced
 * structured output, no tools and a single step.
 *
 * The JSON Schema array is converted to the SDK's typed properties with
 * Laravel's own deserializer (`JsonSchema::fromArray()`), property by
 * property, keeping `required`. The conversion runs in the constructor, so
 * a schema the SDK cannot represent fails before any provider is called.
 *
 * When no model is given, `economico` uses the provider's cheapest text
 * model and `principale` its default one.
 *
 * @internal Constructed by {@see LaravelAiClient}; not part of this package's API.
 */
final class LaravelAiStructuredAgent implements Agent, HasStructuredOutput, HasTools
{
    use Promptable;

    /** @var array<string, Type> */
    private readonly array $properties;

    /**
     * @param  array<string, mixed>  $jsonSchema
     *
     * @throws InvalidArgumentException when the schema cannot be represented
     */
    public function __construct(
        private readonly string $instructions,
        array $jsonSchema,
        private readonly bool $economico,
    ) {
        $this->properties = self::properties($jsonSchema);
    }

    public function instructions(): string
    {
        return $this->instructions;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->properties;
    }

    /**
     * @return iterable<mixed>
     */
    public function tools(): iterable
    {
        return [];
    }

    /**
     * One provider call, never an agent loop: the flow node decides what
     * happens next.
     */
    public function maxSteps(): int
    {
        return 1;
    }

    protected function getDefaultModelFor(TextProvider $provider): string
    {
        return $this->economico ? $provider->cheapestTextModel() : $provider->defaultTextModel();
    }

    /**
     * @param  array<string, mixed>  $jsonSchema
     * @return array<string, Type>
     *
     * @throws InvalidArgumentException
     */
    private static function properties(array $jsonSchema): array
    {
        if (($jsonSchema['type'] ?? 'object') !== 'object') {
            throw new InvalidArgumentException('Structured output needs an object schema at the top level.');
        }

        $required = is_array($jsonSchema['required'] ?? null) ? array_map('strval', $jsonSchema['required']) : [];
        $properties = [];

        foreach ((array) ($jsonSchema['properties'] ?? []) as $name => $definition) {
            if (! is_array($definition)) {
                throw new InvalidArgumentException("Property [{$name}] must be a schema object.");
            }

            /** @var array<string, mixed> $definition */
            $type = JsonSchemaFactory::fromArray($definition);

            if (in_array((string) $name, $required, true)) {
                $type->required();
            }

            $properties[(string) $name] = $type;
        }

        return $properties;
    }
}
