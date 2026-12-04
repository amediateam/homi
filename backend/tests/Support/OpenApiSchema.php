<?php

namespace Tests\Support;

use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * A small validator of answers against the committed OpenAPI file (`docs/api/openapi.json`, OpenAPI 3.1; WP-48,
 * `OpenApiConformanceTest`). It reads what Scramble writes: `type` (a name or a list with `"null"`), `properties`,
 * `required`, `additionalProperties`, `items`, `prefixItems`, `minItems`, `maxItems`, `enum`, `const`, `$ref` to
 * `#/components/schemas/…`, `anyOf`, `oneOf` and `allOf`. Formats, patterns and string lengths are not checked: the
 * test proves the shape of an answer, the requests' own tests prove its values.
 *
 * Strict about keys: the file is generated from the resources, which list every key they write, so a key that an
 * object schema with `properties` does not list is drift and fails, unless the schema allows more keys with
 * `additionalProperties` (`{}` or a schema; the envelope's `meta` does). A schema without `properties` (a free map, or
 * a wrapper of `anyOf`) constrains no keys. This also makes `anyOf` exact: a full listing card does not fit the preview's
 * schema. A value is decoded with objects as `stdClass`, so `{}` and `[]` stay apart; `integer` accepts a whole float
 * as JSON allows (`1.0`), `number` any int or float.
 */
final class OpenApiSchema
{
    /** @var array<string, mixed> */
    private array $document;

    /** @param  array<string, mixed>  $document */
    private function __construct(array $document)
    {
        $this->document = $document;
    }

    /**
     * A validator over a document given as an array (the validator's own tests).
     *
     * @param  array<string, mixed>  $document
     */
    public static function fromDocument(array $document): self
    {
        return new self($document);
    }

    public static function load(?string $path = null): self
    {
        $path ??= dirname(__DIR__, 3).'/docs/api/openapi.json';

        try {
            $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new InvalidArgumentException("The OpenAPI file {$path} does not decode: {$error->getMessage()}");
        }

        return new self(is_array($document) ? $document : []);
    }

    /**
     * Every operation of the file as `METHOD /path` (the path as the file writes it, without the server's `/api/v1`).
     *
     * @return list<string>
     */
    public function operations(): array
    {
        $operations = [];

        foreach ((array) ($this->document['paths'] ?? []) as $path => $methods) {
            foreach (array_keys((array) $methods) as $method) {
                if (in_array($method, ['get', 'put', 'post', 'patch', 'delete'], true)) {
                    $operations[] = strtoupper($method).' '.$path;
                }
            }
        }

        sort($operations);

        return $operations;
    }

    /**
     * The statuses an operation documents.
     *
     * @return list<int>
     */
    public function statuses(string $operation): array
    {
        [$method, $path] = explode(' ', $operation, 2);

        return array_map('intval', array_keys((array) ($this->document['paths'][$path][strtolower($method)]['responses'] ?? [])));
    }

    /**
     * The schema of an answer: the operation's own for a documented status, the shared `ApiError` for an error status
     * it does not document (`404`, `502`, `503` are documented nowhere), and `null` for an answer without a body
     * (`204`) or a success status the operation does not document — which `errors()` reports.
     *
     * @return array<string, mixed>|null
     */
    public function responseSchema(string $operation, int $status): ?array
    {
        [$method, $path] = explode(' ', $operation, 2);
        $responses = $this->document['paths'][$path][strtolower($method)]['responses'] ?? null;

        if (! is_array($responses)) {
            throw new InvalidArgumentException("The OpenAPI file has no operation {$operation}.");
        }

        $response = $responses[(string) $status] ?? null;

        if (is_array($response) && isset($response['$ref'])) {
            $response = $this->resolve((string) $response['$ref']);
        }

        $schema = is_array($response) ? ($response['content']['application/json']['schema'] ?? null) : null;

        if (is_array($schema)) {
            return $schema;
        }

        return $status >= 400 ? ['$ref' => '#/components/schemas/ApiError'] : null;
    }

    /**
     * The places where an answer breaks the operation's schema, as `path: reason`; empty when it fits.
     *
     * @return list<string>
     */
    public function errors(string $operation, int $status, string $body): array
    {
        [$method, $path] = explode(' ', $operation, 2);
        $documented = $this->document['paths'][$path][strtolower($method)]['responses'] ?? [];
        $schema = $this->responseSchema($operation, $status);

        if ($schema === null) {
            if (isset($documented[(string) $status])) {
                return trim($body) === '' ? [] : ["body: {$operation} {$status} documents no body, the answer has one"];
            }

            return ["status: {$operation} does not document {$status}"];
        }

        try {
            $value = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            return ["body: not JSON ({$error->getMessage()})"];
        }

        return $this->check($schema, $value, '$');
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function check(array $schema, mixed $value, string $at): array
    {
        if (isset($schema['$ref'])) {
            return $this->check($this->resolve((string) $schema['$ref']), $value, $at);
        }

        $errors = [];

        foreach ((array) ($schema['allOf'] ?? []) as $part) {
            $errors = [...$errors, ...$this->check((array) $part, $value, $at)];
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (! isset($schema[$keyword])) {
                continue;
            }

            $fits = 0;
            $reasons = [];

            foreach ((array) $schema[$keyword] as $index => $part) {
                $partErrors = $this->check((array) $part, $value, $at);
                $fits += $partErrors === [] ? 1 : 0;
                $reasons[] = "#{$index}: ".($partErrors[0] ?? 'fits');
            }

            if ($fits === 0 || ($keyword === 'oneOf' && $fits > 1)) {
                $errors[] = "{$at}: fits {$fits} of the {$keyword} schemas (".implode('; ', $reasons).')';
            }
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$at}: is not the constant ".json_encode($schema['const']);
        }

        if (isset($schema['enum']) && ! in_array($value, (array) $schema['enum'], true)) {
            $errors[] = "{$at}: ".json_encode($value).' is not one of '.json_encode($schema['enum']);
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];

            if (! $this->hasType($value, $types)) {
                return [...$errors, "{$at}: is ".self::typeOf($value).', expected '.implode('|', $types)];
            }
        }

        if ($value instanceof stdClass) {
            $errors = [...$errors, ...$this->checkObject($schema, $value, $at)];
        }

        if (is_array($value)) {
            $errors = [...$errors, ...$this->checkList($schema, $value, $at)];
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<int|string, mixed>  $value
     * @return list<string>
     */
    private function checkList(array $schema, array $value, string $at): array
    {
        $errors = [];
        $prefix = array_values((array) ($schema['prefixItems'] ?? []));

        if (isset($schema['minItems']) && count($value) < (int) $schema['minItems']) {
            $errors[] = "{$at}: has ".count($value)." items, at least {$schema['minItems']} expected";
        }

        if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
            $errors[] = "{$at}: has ".count($value)." items, at most {$schema['maxItems']} expected";
        }

        foreach (array_values($value) as $index => $item) {
            $itemSchema = $prefix[$index] ?? ($schema['items'] ?? null);

            if ($itemSchema === false) {
                $errors[] = "{$at}[{$index}]: no item is allowed here";
            } elseif (is_array($itemSchema)) {
                $errors = [...$errors, ...$this->check($itemSchema, $item, "{$at}[{$index}]")];
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function checkObject(array $schema, stdClass $value, string $at): array
    {
        $errors = [];
        $fields = get_object_vars($value);
        $properties = (array) ($schema['properties'] ?? []);

        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (! array_key_exists((string) $name, $fields)) {
                $errors[] = "{$at}.{$name}: is required and missing";
            }
        }

        foreach ($fields as $name => $field) {
            if (isset($properties[$name])) {
                $errors = [...$errors, ...$this->check((array) $properties[$name], $field, "{$at}.{$name}")];
            } elseif ((isset($schema['properties']) && ! array_key_exists('additionalProperties', $schema)) || ($schema['additionalProperties'] ?? null) === false) {
                $errors[] = "{$at}.{$name}: is not a property of the schema";
            } elseif (is_array($schema['additionalProperties'] ?? null) && $schema['additionalProperties'] !== []) {
                $errors = [...$errors, ...$this->check($schema['additionalProperties'], $field, "{$at}.{$name}")];
            }
        }

        return $errors;
    }

    /** @param  list<mixed>  $types */
    private function hasType(mixed $value, array $types): bool
    {
        foreach ($types as $type) {
            $fits = match ($type) {
                'null' => $value === null,
                'boolean' => is_bool($value),
                'string' => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value),
                'number' => is_int($value) || is_float($value),
                'array' => is_array($value),
                'object' => $value instanceof stdClass,
                default => throw new InvalidArgumentException('Unknown schema type '.json_encode($type)),
            };

            if ($fits) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function resolve(string $ref): array
    {
        if (! str_starts_with($ref, '#/')) {
            throw new InvalidArgumentException("Only local references are read, not {$ref}.");
        }

        $node = $this->document;

        foreach (explode('/', substr($ref, 2)) as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);

            if (! is_array($node) || ! array_key_exists($part, $node)) {
                throw new InvalidArgumentException("The reference {$ref} does not resolve.");
            }

            $node = $node[$part];
        }

        return is_array($node) ? $node : [];
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
    }
}
