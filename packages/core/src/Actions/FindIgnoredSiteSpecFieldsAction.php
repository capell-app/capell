<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Support\CapellSiteSpecSchema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Lists the fields of a SiteSpec payload that an import does not use, so the
 * import can say so instead of dropping them silently. A field is ignored when
 * the SiteSpec schema does not define it, or when the schema accepts it but no
 * import step reads it.
 *
 * @method static list<string> run(array<array-key, mixed> $payload)
 */
final class FindIgnoredSiteSpecFieldsAction
{
    use AsFake;
    use AsObject;

    /** Fields the schema accepts that no import step reads, as dotted paths with `*` for a list index. */
    public const array ACCEPTED_BUT_UNUSED = [
        'pages.*.url',
        'pages.*.sections.*.summary',
        'pages.*.sections.*.meta',
    ];

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<string> Dotted paths, in payload order
     */
    public function handle(array $payload): array
    {
        $ignored = [];
        $this->walk($payload, CapellSiteSpecSchema::toArray(), '', '', $ignored);

        return $ignored;
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $ignored
     */
    private function walk(array $value, array $schema, string $path, string $pattern, array &$ignored): void
    {
        if (isset($schema['items']) && is_array($schema['items']) && array_is_list($value)) {
            foreach ($value as $index => $item) {
                if (is_array($item)) {
                    $this->walk($item, $schema['items'], $this->join($path, (string) $index), $this->join($pattern, '*'), $ignored);
                }
            }

            return;
        }

        if (! isset($schema['properties']) || ! is_array($schema['properties'])) {
            return;
        }

        /** @var array<string, array<string, mixed>> $properties */
        $properties = $schema['properties'];

        foreach ($value as $key => $nested) {
            $key = (string) $key;
            $nestedPath = $this->join($path, $key);
            $nestedPattern = $this->join($pattern, $key);

            // A `$schema` pointer is for editors and validators, not the import.
            if ($path === '' && $key === '$schema') {
                continue;
            }

            if (! array_key_exists($key, $properties)) {
                if (($schema['additionalProperties'] ?? true) === false) {
                    $ignored[] = $nestedPath;
                }

                continue;
            }

            if (in_array($nestedPattern, self::ACCEPTED_BUT_UNUSED, true)) {
                if (! in_array($nested, [null, [], ''], true)) {
                    $ignored[] = $nestedPath;
                }

                continue;
            }

            if (is_array($nested)) {
                $this->walk($nested, $properties[$key], $nestedPath, $nestedPattern, $ignored);
            }
        }
    }

    private function join(string $path, string $segment): string
    {
        return $path === '' ? $segment : $path . '.' . $segment;
    }
}
