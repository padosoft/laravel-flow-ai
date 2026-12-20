<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Tests\Unit\Support;

use Padosoft\LaravelFlowAI\Support\OutputSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OutputSchemaTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function full(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'sintesi' => ['type' => 'string', 'maxLength' => 10, 'description' => 'Sintesi'],
                'esito' => ['type' => 'string', 'enum' => ['alto', 'basso']],
                'punteggio' => ['type' => 'number'],
                'giorni' => ['type' => 'integer'],
                'urgente' => ['type' => 'boolean'],
                'tag' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 3],
                'voci' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'nome' => ['type' => 'string'],
                    'importo' => ['type' => 'number'],
                ]]],
            ],
            'required' => ['sintesi', 'esito'],
        ];
    }

    public function test_a_full_schema_is_valid(): void
    {
        self::assertSame([], OutputSchema::errorsFor(self::full()));
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    #[DataProvider('invalidSchemas')]
    public function test_invalid_schemas_are_rejected(array $schema): void
    {
        self::assertNotSame([], OutputSchema::errorsFor($schema));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidSchemas(): iterable
    {
        yield 'empty' => [[]];
        yield 'not an object' => [['type' => 'array', 'properties' => ['a' => ['type' => 'string']]]];
        yield 'no properties' => [['type' => 'object']];
        yield 'empty properties' => [['type' => 'object', 'properties' => []]];
        yield 'list properties' => [['type' => 'object', 'properties' => [['type' => 'string']]]];
        yield 'unknown top keyword' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'oneOf' => []]];
        yield 'additionalProperties true' => [['type' => 'object', 'additionalProperties' => true, 'properties' => ['a' => ['type' => 'string']]]];
        yield 'uppercase name' => [['type' => 'object', 'properties' => ['Nome' => ['type' => 'string']]]];
        yield 'name starting with digit' => [['type' => 'object', 'properties' => ['1a' => ['type' => 'string']]]];
        yield 'name too long' => [['type' => 'object', 'properties' => [str_repeat('a', 41) => ['type' => 'string']]]];
        yield 'dash in name' => [['type' => 'object', 'properties' => ['a-b' => ['type' => 'string']]]];
        yield 'property not an object' => [['type' => 'object', 'properties' => ['a' => 'string']]];
        yield 'unknown type' => [['type' => 'object', 'properties' => ['a' => ['type' => 'null']]]];
        yield 'nested object property' => [['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'string']]]]]];
        yield 'unknown property keyword' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'pattern' => '.*']]]];
        yield 'maxLength on number' => [['type' => 'object', 'properties' => ['a' => ['type' => 'number', 'maxLength' => 5]]]];
        yield 'maxLength zero' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 0]]]];
        yield 'maxLength over 2000' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => 2001]]]];
        yield 'maxLength not int' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'maxLength' => '5']]]];
        yield 'empty enum' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'enum' => []]]]];
        yield 'enum over 20' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'enum' => array_map(static fn (int $i): string => 'v'.$i, range(1, 21))]]]];
        yield 'enum non string' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'enum' => ['x', 3]]]]];
        yield 'enum duplicates' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'enum' => ['x', 'x']]]]];
        yield 'description not string' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'description' => 3]]]];
        yield 'array without items' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array']]]];
        yield 'array of boolean' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'boolean']]]]];
        yield 'array of arrays' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]]]]];
        yield 'maxItems over 100' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 101]]]];
        yield 'maxItems zero' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => 0]]]];
        yield 'items object without properties' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'object']]]]];
        yield 'items object with array property' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['b' => ['type' => 'array', 'items' => ['type' => 'string']]]]]]]];
        yield 'items object with bad name' => [['type' => 'object', 'properties' => ['a' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['B' => ['type' => 'string']]]]]]];
        yield 'required unknown property' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => ['b']]];
        yield 'required not a list' => [['type' => 'object', 'properties' => ['a' => ['type' => 'string']], 'required' => 'a']];
    }

    public function test_property_count_follows_the_limit(): void
    {
        $twelve = ['type' => 'object', 'properties' => array_fill_keys(array_map(static fn (int $i): string => 'p'.$i, range(1, 12)), ['type' => 'string'])];
        $thirteen = ['type' => 'object', 'properties' => $twelve['properties'] + ['p13' => ['type' => 'string']]];

        self::assertSame([], OutputSchema::errorsFor($twelve));
        self::assertNotSame([], OutputSchema::errorsFor($thirteen));
        self::assertSame([], OutputSchema::errorsFor($thirteen, 13));
        self::assertNotSame([], OutputSchema::errorsFor($twelve, 11));
    }

    public function test_boundary_values_are_accepted(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'a' => ['type' => 'string', 'maxLength' => 2000],
            'b' => ['type' => 'array', 'items' => ['type' => 'integer'], 'maxItems' => 100],
            'c' => ['type' => 'string', 'enum' => array_map(static fn (int $i): string => 'v'.$i, range(1, 20))],
            str_repeat('n', 40) => ['type' => 'boolean'],
        ]];

        self::assertSame([], OutputSchema::errorsFor($schema));
    }

    public function test_for_model_closes_every_object_and_requires_everything(): void
    {
        $model = OutputSchema::forModel(self::full());

        self::assertFalse($model['additionalProperties']);
        self::assertSame(['sintesi', 'esito', 'punteggio', 'giorni', 'urgente', 'tag', 'voci'], $model['required']);
        self::assertFalse($model['properties']['voci']['items']['additionalProperties']);
        self::assertSame(['nome', 'importo'], $model['properties']['voci']['items']['required']);
    }

    public function test_a_valid_answer_passes(): void
    {
        $data = [
            'sintesi' => 'ok', 'esito' => 'alto', 'punteggio' => 3, 'giorni' => 4.0, 'urgente' => false,
            'tag' => ['a', 'b'], 'voci' => [['nome' => 'x', 'importo' => 1.5]],
        ];

        self::assertSame([], OutputSchema::validate(self::full(), $data));
    }

    public function test_optional_properties_may_be_missing(): void
    {
        self::assertSame([], OutputSchema::validate(self::full(), ['sintesi' => 'ok', 'esito' => 'basso']));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    #[DataProvider('invalidAnswers')]
    public function test_invalid_answers_are_rejected_without_leaking_values(array $data): void
    {
        $errors = OutputSchema::validate(self::full(), $data);

        self::assertNotSame([], $errors);
        self::assertStringNotContainsString('SEGRETO', implode("\n", $errors));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidAnswers(): iterable
    {
        $base = ['sintesi' => 'ok', 'esito' => 'alto'];

        yield 'missing required' => [['esito' => 'alto']];
        yield 'extra property' => [$base + ['SEGRETO' => 1]];
        yield 'enum miss' => [['sintesi' => 'ok', 'esito' => 'SEGRETO']];
        yield 'string expected' => [['sintesi' => 5, 'esito' => 'alto']];
        yield 'number as string' => [$base + ['punteggio' => 'SEGRETO']];
        yield 'integer fractional' => [$base + ['giorni' => 1.5]];
        yield 'boolean as string' => [$base + ['urgente' => 'true']];
        yield 'list expected' => [$base + ['tag' => 'SEGRETO']];
        yield 'list item type' => [$base + ['tag' => ['a', 5]]];
        yield 'too many items' => [$base + ['tag' => ['a', 'b', 'c', 'd']]];
        yield 'item object missing property' => [$base + ['voci' => [['nome' => 'x']]]];
        yield 'item object extra property' => [$base + ['voci' => [['nome' => 'x', 'importo' => 1, 'altro' => 1]]]];
        yield 'item not an object' => [$base + ['voci' => ['SEGRETO']]];
        yield 'null value' => [['sintesi' => null, 'esito' => 'alto']];
    }

    public function test_answer_that_is_a_list_is_rejected(): void
    {
        self::assertNotSame([], OutputSchema::validate(self::full(), ['a', 'b']));
        self::assertNotSame([], OutputSchema::validate(self::full(), 'testo'));
    }

    public function test_normalize_cuts_texts_to_their_maximum_multibyte_safe(): void
    {
        $data = OutputSchema::normalize(self::full(), [
            'sintesi' => str_repeat('è', 50),
            'esito' => 'alto',
            'giorni' => 4.0,
            'voci' => [['nome' => str_repeat('x', 3000), 'importo' => 2]],
        ]);

        self::assertSame(str_repeat('è', 10), $data['sintesi']);
        self::assertSame(4, $data['giorni']);
        self::assertSame(2000, mb_strlen($data['voci'][0]['nome']));
    }
}
