<?php

use Tests\Support\OpenApiSchema;

/*
 * WP-48: the validator of the contract tests checked on hand-made schemas, so a validator that accepts everything
 * cannot leave `OpenApiConformanceTest` green.
 */

/** One operation `GET /thing` answering `200` with `$schema`, `204` without a body and errors in `ApiError`. */
function validatorFor(array $schema, array $components = []): OpenApiSchema
{
    return OpenApiSchema::fromDocument([
        'paths' => [
            '/thing' => ['get' => ['responses' => [
                '200' => ['content' => ['application/json' => ['schema' => $schema]]],
                '401' => ['$ref' => '#/components/responses/Unauthenticated'],
            ]]],
            '/gone' => ['delete' => ['responses' => ['204' => ['description' => '']]]],
        ],
        'components' => [
            'schemas' => [...$components, 'ApiError' => [
                'type' => 'object',
                'properties' => ['success' => ['type' => 'boolean', 'enum' => [false]], 'message' => ['type' => 'string'], 'code' => ['type' => 'string']],
                'required' => ['success', 'message', 'code'],
            ]],
            'responses' => ['Unauthenticated' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ApiError']]]]],
        ],
    ]);
}

function validatorErrors(array $schema, mixed $value, array $components = []): array
{
    return validatorFor($schema, $components)->errors('GET /thing', 200, (string) json_encode($value));
}

it('accepts what fits and refuses what does not', function (array $schema, mixed $fits, mixed $breaks, array $components = []): void {
    expect(validatorErrors($schema, $fits, $components))->toBe([])
        ->and(validatorErrors($schema, $breaks, $components))->not->toBe([]);
})->with([
    'a type list with null' => [['type' => ['string', 'null']], null, 1],
    'integer refuses a fraction' => [['type' => 'integer'], 3, 1.5],
    'number takes an int' => [['type' => 'number'], 3, '3'],
    'boolean' => [['type' => 'boolean'], false, 0],
    'enum' => [['type' => 'string', 'enum' => ['a', 'b']], 'b', 'c'],
    'const' => [['const' => 'PUT'], 'PUT', 'POST'],
    'required' => [['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']], ['a' => 1], ['b' => 1]],
    'a key the schema does not list' => [['type' => 'object', 'properties' => ['a' => ['type' => 'integer']]], ['a' => 1], ['a' => 1, 'b' => 2]],
    'additionalProperties as a schema' => [['type' => 'object', 'additionalProperties' => ['type' => 'string']], ['x' => 'y'], ['x' => 1]],
    'an object is not a list' => [['type' => 'array', 'items' => ['type' => 'string']], ['a', 'b'], ['k' => 'a']],
    'items' => [['type' => 'array', 'items' => ['type' => 'string']], ['a'], ['a', 2]],
    'prefixItems and maxItems' => [['type' => 'array', 'prefixItems' => [['type' => 'number'], ['type' => 'number']], 'minItems' => 2, 'maxItems' => 2], [1, 2.5], [1, 2, 3]],
    'minItems' => [['type' => 'array', 'minItems' => 2], [1, 2], [1]],
    '$ref' => [['$ref' => '#/components/schemas/Thing'], ['id' => 'x'], ['id' => 7], ['Thing' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string']], 'required' => ['id']]]],
    'anyOf is exact with listed keys' => [
        ['anyOf' => [['$ref' => '#/components/schemas/Small'], ['$ref' => '#/components/schemas/Big']]],
        ['a' => 1, 'b' => 'x'],
        ['a' => 1, 'b' => 2],
        [
            'Small' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'required' => ['a']],
            'Big' => ['type' => 'object', 'properties' => ['a' => ['type' => 'integer'], 'b' => ['type' => 'string']], 'required' => ['a', 'b']],
        ],
    ],
    'oneOf needs a fit' => [['oneOf' => [['type' => 'integer'], ['type' => 'string']]], 1, 1.5],
    'allOf needs every part' => [['allOf' => [['type' => 'object', 'properties' => ['a' => ['type' => 'integer']], 'additionalProperties' => true], ['required' => ['a']]]], ['a' => 1], ['b' => 1]],
]);

it('refuses two fits of oneOf', function (): void {
    expect(validatorErrors(['oneOf' => [['type' => 'number'], ['type' => 'integer']]], 1))->not->toBe([]);
});

it('validates an undocumented error status against ApiError, and refuses an undocumented success status', function (): void {
    $validator = validatorFor(['type' => 'object']);

    expect($validator->errors('GET /thing', 503, '{"success":false,"message":"x","code":"source_unavailable"}'))->toBe([])
        ->and($validator->errors('GET /thing', 503, '{"success":false,"message":"x"}'))->not->toBe([])
        ->and($validator->errors('GET /thing', 401, '{"success":true}'))->not->toBe([])
        ->and($validator->errors('GET /thing', 201, '{}'))->toBe(['status: GET /thing does not document 201'])
        ->and($validator->errors('GET /thing', 204, ''))->toBe(['status: GET /thing does not document 204'])
        ->and($validator->errors('DELETE /gone', 204, ''))->toBe([])
        ->and($validator->errors('DELETE /gone', 204, '{}'))->not->toBe([]);
});

it('lists the operations of the file', function (): void {
    expect(validatorFor(['type' => 'object'])->operations())->toBe(['DELETE /gone', 'GET /thing'])
        ->and(OpenApiSchema::load()->operations())->toHaveCount(65);
});
