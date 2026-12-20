<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlowAI\Support;

/**
 * The declared output schema accepted by `ai.analizza`: a small, closed
 * subset of JSON Schema that is cheap to validate and safe to send to any
 * provider.
 *
 * Accepted shape: `{type: 'object', properties, required?}` with at most
 * `$maxProperties` properties named `^[a-z][a-z0-9_]{0,39}$`. A property is
 * `string` (optional `maxLength` up to 2000, or an `enum` of at most 20
 * strings), `number`, `integer`, `boolean`, or an `array` (optional
 * `maxItems` up to 100) of `string` | `number` | `integer` or of flat objects
 * whose properties are the scalar types above (one level of nesting).
 * Every property may carry a `description`.
 *
 * @api
 */
final class OutputSchema
{
    public const DEFAULT_MAX_PROPERTIES = 12;

    public const MAX_STRING_LENGTH = 2000;

    public const MAX_ENUM_VALUES = 20;

    public const MAX_ITEMS = 100;

    private const NAME_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    private const SCALARS = ['string', 'number', 'integer', 'boolean'];

    private const LIST_ITEM_SCALARS = ['string', 'number', 'integer'];

    /**
     * Structural errors of a declared schema (empty = valid).
     *
     * @param  array<mixed>  $schema
     * @return list<string>
     */
    public static function errorsFor(array $schema, int $maxProperties = self::DEFAULT_MAX_PROPERTIES): array
    {
        $errors = [];

        self::objectErrors($schema, '', $maxProperties, true, $errors);

        return $errors;
    }

    /**
     * The schema to send to the model: `additionalProperties: false` and
     * every property listed as `required`, at every object level. Assumes
     * the schema passed {@see errorsFor()}.
     *
     * @param  array<mixed>  $schema
     * @return array<string, mixed>
     */
    public static function forModel(array $schema): array
    {
        return self::closeObject($schema);
    }

    /**
     * Errors of an answer against the schema (empty = valid), as
     * `path: reason` lines that never contain the answer's values.
     * Extra properties and wrong types are errors; a property missing from
     * the answer is an error only when the schema declares it `required`.
     * Over-long texts are not errors: {@see normalize()} cuts them.
     *
     * @param  array<mixed>  $schema
     * @return list<string>
     */
    public static function validate(array $schema, mixed $data): array
    {
        $errors = [];

        self::validateObject($schema, $data, '', $errors);

        return $errors;
    }

    /**
     * Cuts every text to its `maxLength` (2000 when none is declared),
     * multibyte-safe. Assumes the answer passed {@see validate()}.
     *
     * @param  array<mixed>  $schema
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalize(array $schema, array $data): array
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $out = [];

        foreach ($properties as $name => $definition) {
            if (! is_string($name) || ! is_array($definition) || ! array_key_exists($name, $data)) {
                continue;
            }

            $out[$name] = self::normalizeValue($definition, $data[$name]);
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $schema
     * @param  list<string>  $errors
     */
    private static function objectErrors(array $schema, string $path, int $maxProperties, bool $top, array &$errors): void
    {
        $where = $path === '' ? 'schema' : $path;
        $allowed = $top ? ['type', 'properties', 'required', 'description', 'additionalProperties'] : ['type', 'properties', 'required', 'description'];

        foreach (array_keys($schema) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors[] = "{$where}: unsupported keyword '{$key}'";
            }
        }

        if (($schema['type'] ?? null) !== 'object') {
            $errors[] = "{$where}: type must be 'object'";
        }

        if (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== false) {
            $errors[] = "{$where}: additionalProperties must be false";
        }

        if (array_key_exists('description', $schema) && ! is_string($schema['description'])) {
            $errors[] = "{$where}: description must be a string";
        }

        $properties = $schema['properties'] ?? null;

        if (! is_array($properties) || $properties === [] || array_is_list($properties)) {
            $errors[] = "{$where}: properties must be a non-empty object";

            return;
        }

        if (count($properties) > $maxProperties) {
            $errors[] = "{$where}: at most {$maxProperties} properties";
        }

        foreach ($properties as $name => $definition) {
            $name = (string) $name;
            $field = $path === '' ? $name : $path.'.'.$name;

            if (preg_match(self::NAME_PATTERN, $name) !== 1) {
                $errors[] = "{$field}: invalid property name";
            }

            if (! is_array($definition)) {
                $errors[] = "{$field}: must be an object";

                continue;
            }

            self::propertyErrors($definition, $field, $maxProperties, ! $top, $errors);
        }

        if (array_key_exists('required', $schema)) {
            $required = $schema['required'];

            if (! is_array($required) || ! array_is_list($required)) {
                $errors[] = "{$where}: required must be a list of property names";
            } else {
                foreach ($required as $name) {
                    if (! is_string($name) || ! array_key_exists($name, $properties)) {
                        $errors[] = "{$where}: required lists an unknown property";
                    }
                }
            }
        }
    }

    /**
     * @param  array<mixed>  $definition
     * @param  list<string>  $errors
     */
    private static function propertyErrors(array $definition, string $field, int $maxProperties, bool $flat, array &$errors): void
    {
        $type = $definition['type'] ?? null;

        if (! is_string($type) || ! in_array($type, [...self::SCALARS, 'array'], true)) {
            $errors[] = "{$field}: type must be one of string, number, integer, boolean, array";

            return;
        }

        if ($flat && $type === 'array') {
            $errors[] = "{$field}: items objects take scalar properties only";

            return;
        }

        $allowed = ['type', 'description'];

        if ($type === 'string') {
            $allowed = [...$allowed, 'maxLength', 'enum'];
        } elseif ($type === 'array') {
            $allowed = [...$allowed, 'items', 'maxItems'];
        }

        foreach (array_keys($definition) as $key) {
            if (! in_array($key, $allowed, true)) {
                $errors[] = "{$field}: unsupported keyword '{$key}'";
            }
        }

        if (array_key_exists('description', $definition) && ! is_string($definition['description'])) {
            $errors[] = "{$field}: description must be a string";
        }

        if ($type === 'string') {
            self::stringErrors($definition, $field, $errors);
        } elseif ($type === 'array') {
            self::arrayErrors($definition, $field, $maxProperties, $errors);
        }
    }

    /**
     * @param  array<mixed>  $definition
     * @param  list<string>  $errors
     */
    private static function stringErrors(array $definition, string $field, array &$errors): void
    {
        if (array_key_exists('maxLength', $definition)) {
            $max = $definition['maxLength'];

            if (! is_int($max) || $max < 1 || $max > self::MAX_STRING_LENGTH) {
                $errors[] = $field.': maxLength must be an integer between 1 and '.self::MAX_STRING_LENGTH;
            }
        }

        if (! array_key_exists('enum', $definition)) {
            return;
        }

        $enum = $definition['enum'];

        if (! is_array($enum) || ! array_is_list($enum) || $enum === [] || count($enum) > self::MAX_ENUM_VALUES) {
            $errors[] = $field.': enum must be a list of 1 to '.self::MAX_ENUM_VALUES.' strings';

            return;
        }

        foreach ($enum as $value) {
            if (! is_string($value) || $value === '') {
                $errors[] = "{$field}: enum values must be non-empty strings";

                return;
            }
        }

        if (count(array_unique($enum)) !== count($enum)) {
            $errors[] = "{$field}: enum values must be unique";
        }
    }

    /**
     * @param  array<mixed>  $definition
     * @param  list<string>  $errors
     */
    private static function arrayErrors(array $definition, string $field, int $maxProperties, array &$errors): void
    {
        if (array_key_exists('maxItems', $definition)) {
            $max = $definition['maxItems'];

            if (! is_int($max) || $max < 1 || $max > self::MAX_ITEMS) {
                $errors[] = $field.': maxItems must be an integer between 1 and '.self::MAX_ITEMS;
            }
        }

        $items = $definition['items'] ?? null;

        if (! is_array($items)) {
            $errors[] = "{$field}: items is required";

            return;
        }

        $itemType = $items['type'] ?? null;

        if (in_array($itemType, self::LIST_ITEM_SCALARS, true)) {
            foreach (array_keys($items) as $key) {
                if ($key !== 'type') {
                    $errors[] = "{$field}: unsupported keyword 'items.{$key}'";
                }
            }

            return;
        }

        if ($itemType !== 'object') {
            $errors[] = "{$field}: items type must be string, number, integer or object";

            return;
        }

        self::objectErrors($items, $field.'[]', $maxProperties, false, $errors);
    }

    /**
     * @param  array<mixed>  $definition
     * @return array<string, mixed>
     */
    private static function closeObject(array $definition): array
    {
        $properties = is_array($definition['properties'] ?? null) ? $definition['properties'] : [];
        $closed = [];

        foreach ($properties as $name => $property) {
            if (! is_array($property)) {
                continue;
            }

            if (($property['type'] ?? null) === 'array' && is_array($property['items'] ?? null) && ($property['items']['type'] ?? null) === 'object') {
                $property['items'] = self::closeObject($property['items']);
            }

            $closed[(string) $name] = $property;
        }

        $result = $definition;
        $result['type'] = 'object';
        $result['properties'] = $closed;
        $result['required'] = array_map('strval', array_keys($closed));
        $result['additionalProperties'] = false;

        return $result;
    }

    /**
     * @param  array<mixed>  $schema
     * @param  list<string>  $errors
     */
    private static function validateObject(array $schema, mixed $data, string $path, array &$errors): void
    {
        $where = $path === '' ? 'data' : $path;

        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            $errors[] = "{$where}: must be an object";

            return;
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];

        foreach (array_keys($data) as $key) {
            if (! array_key_exists($key, $properties)) {
                // The name comes from the model: never echoed.
                $errors[] = "{$where}: unexpected property";
            }
        }

        foreach ($properties as $name => $definition) {
            $name = (string) $name;
            $field = $path === '' ? $name : $path.'.'.$name;

            if (! array_key_exists($name, $data)) {
                if (in_array($name, $required, true)) {
                    $errors[] = "{$field}: missing";
                }

                continue;
            }

            if (is_array($definition)) {
                self::validateValue($definition, $data[$name], $field, $errors);
            }
        }
    }

    /**
     * @param  array<mixed>  $definition
     * @param  list<string>  $errors
     */
    private static function validateValue(array $definition, mixed $value, string $field, array &$errors): void
    {
        $type = $definition['type'] ?? null;

        switch ($type) {
            case 'string':
                if (! is_string($value)) {
                    $errors[] = "{$field}: must be a string";
                } elseif (isset($definition['enum']) && is_array($definition['enum']) && ! in_array($value, $definition['enum'], true)) {
                    $errors[] = "{$field}: not one of the allowed values";
                }

                return;
            case 'number':
                if (! is_int($value) && ! is_float($value)) {
                    $errors[] = "{$field}: must be a number";
                }

                return;
            case 'integer':
                if (! is_int($value) && ! (is_float($value) && is_finite($value) && floor($value) === $value)) {
                    $errors[] = "{$field}: must be an integer";
                }

                return;
            case 'boolean':
                if (! is_bool($value)) {
                    $errors[] = "{$field}: must be a boolean";
                }

                return;
            case 'array':
                self::validateList($definition, $value, $field, $errors);

                return;
        }
    }

    /**
     * @param  array<mixed>  $definition
     * @param  list<string>  $errors
     */
    private static function validateList(array $definition, mixed $value, string $field, array &$errors): void
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[] = "{$field}: must be a list";

            return;
        }

        $max = is_int($definition['maxItems'] ?? null) ? $definition['maxItems'] : self::MAX_ITEMS;

        if (count($value) > $max) {
            $errors[] = "{$field}: at most {$max} items";

            return;
        }

        $items = is_array($definition['items'] ?? null) ? $definition['items'] : [];

        foreach ($value as $index => $item) {
            if (($items['type'] ?? null) === 'object') {
                self::validateObject(self::requireAll($items), $item, "{$field}[{$index}]", $errors);
            } else {
                self::validateValue($items, $item, "{$field}[{$index}]", $errors);
            }
        }
    }

    /**
     * Items objects are declared without `required`: the model is asked for
     * every property, so every property must be there.
     *
     * @param  array<mixed>  $items
     * @return array<mixed>
     */
    private static function requireAll(array $items): array
    {
        $properties = is_array($items['properties'] ?? null) ? $items['properties'] : [];
        $items['required'] = array_map('strval', array_keys($properties));

        return $items;
    }

    /**
     * @param  array<mixed>  $definition
     */
    private static function normalizeValue(array $definition, mixed $value): mixed
    {
        $type = $definition['type'] ?? null;

        if ($type === 'string' && is_string($value)) {
            $max = is_int($definition['maxLength'] ?? null) ? $definition['maxLength'] : self::MAX_STRING_LENGTH;

            return mb_substr($value, 0, $max);
        }

        if ($type === 'integer' && is_float($value)) {
            return (int) $value;
        }

        if ($type === 'array' && is_array($value)) {
            $items = is_array($definition['items'] ?? null) ? $definition['items'] : [];
            $out = [];

            foreach ($value as $item) {
                if (($items['type'] ?? null) === 'object' && is_array($item)) {
                    $out[] = self::normalize($items, $item);
                } else {
                    $out[] = self::normalizeValue($items, $item);
                }
            }

            return $out;
        }

        return $value;
    }
}
