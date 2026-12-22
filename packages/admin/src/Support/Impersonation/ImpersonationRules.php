<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Impersonation;

use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Models\Concerns\HasImpersonation;
use Capell\Core\Support\Permissions\TraitUserAccess;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionType;
use ReflectionUnionType;

/**
 * The one place that decides whether someone may act as someone else. Capell's rule and the application's are
 * asked separately and both must allow it, so neither can replace the other, wherever the application wrote its
 * own `canImpersonate()` and `canBeImpersonated()`.
 *
 * A model with the HasImpersonation trait carries Capell's rule in those two methods, and may have changed them on
 * purpose, so what they answer is the whole answer for it.
 */
final readonly class ImpersonationRules
{
    public function __construct(
        private ImpersonationCeiling $ceiling,
        // Asks the User model itself in every install mode, as the trait always has.
        private TraitUserAccess $access,
    ) {}

    /** Whether the model answers for Capell too, because it has Capell's trait. */
    public static function carriedBy(Authenticatable $person): bool
    {
        return in_array(HasImpersonation::class, class_uses_recursive($person), true);
    }

    /** @param string|null $guard The guard that signs the person in, or null for the default one. */
    public function allow(Authenticatable $actor, Authenticatable $target, ?string $guard = null): bool
    {
        if (! $this->allowPerson($actor, $target)) {
            return false;
        }

        $signedIn = $this->signedInBy($guard, $target);

        return $signedIn === $target
            || ($signedIn instanceof Authenticatable && $this->allowPerson($actor, $signedIn));
    }

    /** Capell's rule about the person who asks. */
    public function mayImpersonate(Authenticatable $actor): bool
    {
        return $this->access->hasPermission($actor, CapellPermission::ImpersonateUsers->name());
    }

    /** Capell's rule about the person they want to act as. */
    public function mayBeImpersonated(Authenticatable $target, ?Authenticatable $actor): bool
    {
        return $actor instanceof Authenticatable
            && ! $this->access->hasPermission($target, CapellPermission::ImpersonateUsers->name())
            && ! $this->isPrivileged($target)
            && $this->ceiling->permits($actor, $target);
    }

    private function allowPerson(Authenticatable $actor, Authenticatable $person): bool
    {
        return $this->capellAllows($actor, $person)
            && $this->modelAllows($actor, 'canImpersonate', $person)
            && $this->modelAllows($person, 'canBeImpersonated', $actor);
    }

    /**
     * Who the guard signs in: it is given only the number of the target and loads its own model by it. That is the
     * target itself, unless the target is of another model than the guard for users loads.
     */
    private function signedInBy(?string $guard, Authenticatable $target): ?Authenticatable
    {
        $users = config('auth.providers.users.model');
        $provider = Auth::createUserProvider(config('auth.guards.' . ($guard ?? Auth::getDefaultDriver()) . '.provider'));

        if ($provider instanceof EloquentUserProvider && is_string($users)) {
            $model = ltrim($provider->getModel(), '\\');

            if ($target::class === $model || ! is_a($model, $users, true)) {
                return $target;
            }
        }

        return $provider?->retrieveById($target->getAuthIdentifier());
    }

    private function capellAllows(Authenticatable $actor, Authenticatable $target): bool
    {
        // Someone of another model, such as a shop's customer, has no access to Capell for its rule to decide about.
        $account = config('auth.providers.users.model');
        if (is_string($account) && ! $target instanceof $account) {
            return true;
        }

        return (self::carriedBy($actor) || $this->mayImpersonate($actor))
            && (self::carriedBy($target) || $this->mayBeImpersonated($target, $actor));
    }

    /**
     * What the model's own method answers, when it has one. It is given the other person if it accepts one, so a
     * rule about who is asking is never answered for nobody. A question that cannot be put is a refusal.
     */
    private function modelAllows(Authenticatable $person, string $method, Authenticatable $other): bool
    {
        $model = new ReflectionObject($person);
        if (! $model->hasMethod($method)) {
            return true;
        }

        $rule = $model->getMethod($method);
        $parameter = $rule->getParameters()[0] ?? null;
        $accepts = $parameter !== null && $this->accepts($parameter->getType(), $other, $rule);

        if ($rule->getNumberOfRequiredParameters() > ($accepts ? 1 : 0) || (! $accepts && $this->asksForAPerson($parameter?->getType()))) {
            return false;
        }

        $answer = $accepts ? $rule->invoke($person, $other) : $rule->invoke($person);

        return $answer instanceof Response ? $answer->allowed() : is_scalar($answer) && (bool) $answer;
    }

    private function accepts(?ReflectionType $type, Authenticatable $person, ReflectionMethod $rule): bool
    {
        return match (true) {
            $type instanceof ReflectionUnionType => array_any($type->getTypes(), fn (ReflectionType $part): bool => $this->accepts($part, $person, $rule)),
            $type instanceof ReflectionIntersectionType => array_all($type->getTypes(), fn (ReflectionType $part): bool => $this->accepts($part, $person, $rule)),
            $type instanceof ReflectionNamedType => match ($type->getName()) {
                'mixed', 'object' => true,
                'self' => $rule->getDeclaringClass()->isInstance($person),
                default => is_a($person, $type->getName()),
            },
            default => true,
        };
    }

    /** Whether it wants a person, though not one of this kind: it would otherwise be told that nobody is asking. */
    private function asksForAPerson(?ReflectionType $type): bool
    {
        return match (true) {
            $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_any($type->getTypes(), $this->asksForAPerson(...)),
            $type instanceof ReflectionNamedType => $type->getName() === 'self' || is_a($type->getName(), Authenticatable::class, true),
            default => false,
        };
    }

    /**
     * Impersonation assumes the target's session without satisfying that account's own two-factor requirement, so a
     * higher-trust account must never be impersonable: super admins and extension authors are refused whether or
     * not they hold the impersonate permission themselves.
     */
    private function isPrivileged(Authenticatable $target): bool
    {
        if ($this->access->isGlobalAdministrator($target)) {
            return true;
        }

        if (! method_exists($target, 'authorProfile')) {
            return false;
        }

        $authorProfile = new ReflectionMethod($target, 'authorProfile')->invoke($target);

        return is_object($authorProfile)
            && method_exists($authorProfile, 'exists')
            && new ReflectionMethod($authorProfile, 'exists')->invoke($authorProfile) === true;
    }
}
