<?php

declare(strict_types=1);

namespace Capell\Core\Support\Manifest;

use Capell\Core\Support\Manifest\Exceptions\InvalidManifestException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Errors\ValidationError;
use RuntimeException;
use stdClass;

/** Validate the shipped schema locally; manifest values never select a schema. */
final class ManifestSchemaValidator
{
    /** @var array<string, mixed> */
    private readonly array $schema;

    private readonly stdClass $schemaObject;

    private readonly CompliantValidator $validator;

    public function __construct()
    {
        $json = file_get_contents(__DIR__ . '/../../../resources/schema/capell-manifest-v3.schema.json');
        throw_if($json === false, RuntimeException::class, 'The Capell manifest schema is unavailable.');

        $this->schemaObject = json_decode($json, flags: JSON_THROW_ON_ERROR);
        $this->schema = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $this->validator = new CompliantValidator(max_errors: PHP_INT_MAX, stop_at_first_error: false);
    }

    /** @param array<string, mixed> $data */
    public function validate(array $data): void
    {
        $this->validateValue($this->jsonValue($data, $this->schema));
    }

    public function validateJson(string $json): void
    {
        $this->validateValue(json_decode($json, flags: JSON_THROW_ON_ERROR));
    }

    private function validateValue(mixed $data): void
    {
        $error = $this->validator->validate($data, $this->schemaObject)->error();
        if (! $error instanceof ValidationError) {
            return;
        }

        /** @var array<string, list<string>> $errors */
        $errors = (new ErrorFormatter)->formatKeyed(
            $error,
            key_formatter: static fn (ValidationError $error): string => implode('.', $error->data()->fullPath()) ?: 'manifest',
        );
        $messages = [];
        foreach ($errors as $path => $reasons) {
            foreach ($reasons as $reason) {
                $messages[] = $path . ': ' . $reason;
            }
        }

        throw new InvalidManifestException(
            'Capell manifest has invalid fields: ' . implode('; ', $messages),
            array_key_first($errors),
        );
    }

    /**
     * PHP array callers cannot distinguish {} from [] at an empty map. Restore only
     * schema-defined object positions; native JSON files are validated without this conversion.
     *
     * @param  array<string, mixed>  $schema
     */
    private function jsonValue(mixed $value, array $schema): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (isset($schema['$ref'])) {
            /** @var array<string, array<string, mixed>> $definitions */
            $definitions = $this->schema['$defs'];
            $schema = $definitions[basename((string) $schema['$ref'])];
        }

        /** @var list<array<string, mixed>> $variants */
        $variants = $schema['oneOf'] ?? [];
        foreach ($variants as $variant) {
            if (($variant['type'] ?? null) === (array_is_list($value) ? 'array' : 'object')) {
                $schema = $variant;
                break;
            }
        }

        $isObject = ! array_is_list($value) || ($value === [] && ($schema['type'] ?? null) === 'object');
        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'] ?? [];
        $result = [];
        foreach ($value as $key => $item) {
            $child = $isObject
                ? ($properties[$key] ?? $schema['additionalProperties'] ?? [])
                : ($schema['items'] ?? []);
            $result[$key] = $this->jsonValue($item, is_array($child) ? $child : []);
        }

        return $isObject ? (object) $result : $result;
    }
}
