<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Illuminate\Auth\Access\Gate;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/** The policy names Laravel itself looks for when nothing changes how it guesses them. */
final class LaravelPolicyNames
{
    /**
     * @return list<string>
     */
    public static function for(string $modelClass): array
    {
        $gate = new Gate(app(), static fn (): null => null);

        /** @var array<string> $names */
        $names = (fn (): array => $this->guessPolicyName($modelClass))->call($gate);

        return array_values($names);
    }

    /** Whether a method of the policy takes this model, as the policies Laravel and Shield generate do. */
    public static function policyNamesModel(string $policyClass, string $modelClass): bool
    {
        if (! class_exists($policyClass)) {
            return false;
        }

        return array_any(
            new ReflectionClass($policyClass)->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn (ReflectionMethod $method): bool => array_any(
                $method->getParameters(),
                static fn (ReflectionParameter $parameter): bool => in_array(
                    $modelClass,
                    explode('|', ltrim((string) $parameter->getType(), '?')),
                    true,
                ),
            ),
        );
    }
}
