<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Illuminate\Auth\Access\Gate;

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
}
