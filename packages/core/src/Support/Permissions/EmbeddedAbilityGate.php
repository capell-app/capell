<?php

declare(strict_types=1);

namespace Capell\Core\Support\Permissions;

use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Closure;
use Illuminate\Auth\Access\Gate as AccessGate;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use ReflectionFunction;

/**
 * The Gate hooks an embedded install adds. One decides only the permission names
 * Capell declares, from Capell's own role assignments. The other runs first and
 * lets Capell's own policies decide abilities on Capell's records (not the host's
 * users or roles, which Capell may lend a policy to), and the abilities Capell and
 * its extensions define themselves, so a host hook
 * that grants everything (Shield's super-admin intercept, say) cannot open Capell
 * to a host account that holds no Capell role. Every other ability returns null,
 * so the host's gates and policies answer as before.
 */
final class EmbeddedAbilityGate
{
    public static function register(Gate $gate): void
    {
        $gate->before(static fn (mixed $user, string $ability): ?bool => resolve(self::class)->answer($user, $ability));

        self::prependPolicyHook($gate);
    }

    public function answer(mixed $user, string $ability): ?bool
    {
        if (! InstallMode::isEmbedded() || ! in_array($ability, resolve(RoleTemplatePermissions::class)->declaredPermissions(), true)) {
            return null;
        }

        return $user instanceof Authenticatable
            && resolve(UserAccess::class)->hasPermission($user, $ability);
    }

    /**
     * Asks Capell's own policy, when the ability is about a Capell record (or record class)
     * and that policy has a method for it, and returns its answer. Null leaves the ability
     * to the rest of the Gate.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function answerFromCapellPolicy(AccessGate $gate, mixed $user, string $ability, array $arguments): mixed
    {
        if (! InstallMode::isEmbedded() || ! $user instanceof Authenticatable || $arguments === []) {
            return null;
        }

        $subject = $arguments[0];

        if (! is_object($subject) && (! is_string($subject) || ! class_exists($subject))) {
            return null;
        }

        if (! $this->isCapellRecord(is_object($subject) ? $subject::class : $subject)) {
            return null;
        }

        $policy = $gate->getPolicyFor($subject);

        if (! is_object($policy) || ! str_starts_with($policy::class, 'Capell\\')) {
            return null;
        }

        // The Gate's own policy call, so the policy's before() and guest rules apply as usual.
        $callback = (fn (): mixed => $this->resolvePolicyCallback($user, $ability, $arguments, $policy))->call($gate);

        if (! is_callable($callback)) {
            return null;
        }

        return $callback() ?? false;
    }

    /**
     * Asks the rule behind an ability that Capell or one of its extensions defined on the Gate, such as who may use an
     * AI feature. Null leaves every ability the host defined to the rest of the Gate.
     *
     * @param  array<int, mixed>  $arguments
     */
    public function answerFromCapellAbility(AccessGate $gate, mixed $user, string $ability, array $arguments): mixed
    {
        if (! InstallMode::isEmbedded() || ! $user instanceof Authenticatable) {
            return null;
        }

        $rule = $gate->abilities()[$ability] ?? null;

        if (! $rule instanceof Closure || ! str_starts_with(new ReflectionFunction($rule)->getClosureScopeClass()->name ?? '', 'Capell\\')) {
            return null;
        }

        return $rule($user, ...$arguments) ?? false;
    }

    /**
     * Puts the policy hook ahead of every Gate hook registered so far. Packages that boot
     * before Capell (Shield among them) have already added theirs; hooks added later are
     * appended after this one anyway.
     */
    private static function prependPolicyHook(Gate $gate): void
    {
        if (! $gate instanceof AccessGate) {
            return;
        }

        $hook = static fn (mixed $user, string $ability, array $arguments = []): mixed => resolve(self::class)->answerFromCapellPolicy($gate, $user, $ability, $arguments)
            ?? resolve(self::class)->answerFromCapellAbility($gate, $user, $ability, $arguments);

        (function () use ($hook): void {
            array_unshift($this->beforeCallbacks, $hook);
        })->call($gate);
    }

    /**
     * Whether the class is one of Capell's own records. The host's user model and the role model
     * are the host's, even when Capell lends them a policy, so the host keeps deciding them.
     *
     * @param  class-string  $class
     */
    private function isCapellRecord(string $class): bool
    {
        if (! str_starts_with($class, 'Capell\\')) {
            return false;
        }

        return array_all([config('auth.providers.users.model'), config('permission.models.role')], fn ($hostModel): bool => ! is_string($hostModel) || ! is_a($class, $hostModel, true));
    }
}
