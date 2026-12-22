<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Data\Install\UserModelInstructionsData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Core\Support\Patching\PatchStatus;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use PhpToken;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Spatie\Permission\Traits\HasRoles;

/**
 * What the developer must add to the User model by hand before Capell Admin can be installed, or null when
 * the install can add it, or when nobody would be locked out of the admin without it.
 *
 * The install edits only a User model it recognises. Any other used to be found out after the database and
 * routes had changed, when no account could open the admin.
 */
final class ResolveUserModelInstructionsAction
{
    use AsFake;
    use AsObject;

    /** Whether someone may be impersonated, named here because the admin package may not be downloaded yet. */
    private const array IMPERSONATION_METHODS = [
        UserModelPatch::IMPERSONATION_TRAIT => ['canImpersonate', 'canBeImpersonated'],
    ];

    private const string ADMIN_PACKAGE = 'capell-app/admin';

    /** The only model the install edits, by the name it must have. */
    private const string PATCHED_MODEL = 'App\\Models\\User';

    /** @param array<int, string> $packages Every package the install sets up or downloads. */
    public function handle(array $packages): ?UserModelInstructionsData
    {
        $model = config('auth.providers.users.model');
        if (! in_array(self::ADMIN_PACKAGE, $packages, true) || InstallMode::isEmbedded() || ! is_string($model)) {
            return null;
        }

        // Read as a file, never loaded: a class loaded here could not take the lines the install is about to add.
        $patch = new UserModelPatch;
        if ($model === self::PATCHED_MODEL && is_file(base_path('app/Models/User.php'))
            && ($patch->probe() !== PatchStatus::Customised || $patch->isReadyForAdmin())) {
            return null;
        }

        if (! class_exists($model)) {
            return null;
        }

        $class = new ReflectionClass($model);
        $traits = class_uses_recursive($model);
        $implements = is_a($model, UserModelPatch::FILAMENT_USER_INTERFACE, true);
        if ($implements && isset($traits[HasRoles::class]) && $class->hasMethod('canAccessPanel')) {
            return null;
        }

        // The application's own rule for who opens the panel stays, so Shield's is not added over it.
        $missing = array_values(array_filter(
            UserModelPatch::ADMIN_TRAITS,
            static fn (string $trait): bool => ! isset($traits[$trait]) && ($trait !== UserModelPatch::PANEL_ACCESS_TRAIT || ! $class->hasMethod('canAccessPanel')),
        ));

        return new UserModelInstructionsData(
            message: (string) __('capell-core::install.user_model.message', ['model' => $model]),
            lines: [
                ...$this->download($missing),
                ...($implements ? [] : $this->interfaceLines($class)),
                ...$this->bodyLines($class, $missing),
                '',
                (string) __('capell-core::install.user_model.rerun'),
            ],
        );
    }

    /**
     * Two of the traits ship with the admin package. Pasting them before it is downloaded would stop the
     * application from loading its User model.
     *
     * @param  list<string>  $missing
     * @return list<string>
     */
    private function download(array $missing): array
    {
        if (array_all($missing, static fn (string $trait): bool => trait_exists($trait))) {
            return [];
        }

        return ['', (string) __('capell-core::install.user_model.download'), '', '    composer require ' . self::ADMIN_PACKAGE . ' -W'];
    }

    /**
     * The class line in full, read without its comments: a skeleton's `// implements MustVerifyEmail` would
     * otherwise swallow anything added after it.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    private function interfaceLines(ReflectionClass $class): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize((string) file_get_contents((string) $class->getFileName())),
            static fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $line = '';
        foreach ($tokens as $index => $token) {
            if (! $token->is(T_CLASS)) {
                continue;
            }

            if (($tokens[$index + 1]->text ?? null) !== $class->getShortName()) {
                continue;
            }

            $start = $index;
            while (($tokens[$start - 1] ?? null)?->is([T_FINAL, T_ABSTRACT, T_READONLY]) === true) {
                $start--;
            }

            $end = $index;
            while (isset($tokens[$end]) && $tokens[$end]->text !== '{') {
                $end++;
            }

            $declaration = array_slice($tokens, $start, $end - $start);
            $line = str_replace(' ,', ',', implode(' ', array_column($declaration, 'text')))
                . (array_any($declaration, static fn (PhpToken $part): bool => $part->is(T_IMPLEMENTS)) ? ', ' : ' implements ');

            break;
        }

        return ['', (string) __('capell-core::install.user_model.interface'), '', '    ' . $line . '\\' . UserModelPatch::FILAMENT_USER_INTERFACE];
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<string>  $missing
     * @return list<string>
     */
    private function bodyLines(ReflectionClass $class, array $missing): array
    {
        // Logging the application already set up is its own, so nothing is added beside it.
        $logs = $class->hasMethod('getActivitylogOptions') || $class->hasMethod('activitiesAsSubject') || $class->hasMethod('activities');
        $body = array_merge(...array_map(
            fn (string $trait): array => $this->traitLines($class, $trait),
            $logs ? $missing : [...$missing, UserModelPatch::LOGGING_TRAIT],
        ));
        foreach ($this->combinedMethods($class, $missing) as $method => $trait) {
            array_push($body, '', ...$this->combinedMethodLines($trait->getMethod($method)));
        }

        if (! $logs) {
            array_push($body, '', ...array_map(
                static fn (string $line): string => $line === '' ? '' : '    ' . $line,
                explode("\n", UserModelPatch::activitylogOptionsMethod()),
            ));
        }

        return $body === [] ? [] : ['', (string) __('capell-core::install.user_model.body'), '', ...$body];
    }

    /**
     * Two traits with a method of the same name stop PHP from loading the class, unless one is chosen. Where both
     * can apply, each is kept under a name of its own for the method that asks them both; otherwise Capell's is
     * chosen, because the admin relies on it. A method written in the class itself needs no choice and stays.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    private function traitLines(ReflectionClass $class, string $trait): array
    {
        $combined = $this->combinedMethods($class, [$trait]);
        $choices = [];
        $replaced = [];
        foreach ($this->methodsOf($trait) as $method) {
            $owner = $this->supplier($class, $method);
            if (! $owner instanceof ReflectionClass) {
                continue;
            }

            if (isset($combined[$method])) {
                $choices[] = '        \\' . $trait . '::' . $method . ' as capell' . ucfirst($method) . ';';
                $choices[] = '        \\' . $owner->getName() . '::' . $method . ' as own' . ucfirst($method) . ';';

                continue;
            }

            $choices[] = '        \\' . $trait . '::' . $method . ' insteadof \\' . $owner->getName() . ';';
            $replaced[] = $method;
        }

        if ($choices === []) {
            return ['    use \\' . $trait . ';'];
        }

        return [
            ...($replaced === [] ? [] : ['    // ' . __('capell-core::install.user_model.replaces', ['methods' => implode(', ', $replaced)])]),
            '    use \\' . $trait . ' {',
            ...$choices,
            '    }',
        ];
    }

    /** @return list<string> */
    private function methodsOf(string $trait): array
    {
        return trait_exists($trait)
            ? array_column(new ReflectionClass($trait)->getMethods(), 'name')
            : (self::IMPERSONATION_METHODS[$trait] ?? []);
    }

    /**
     * The application's own rules about impersonation that can be asked beside Capell's, with the trait each is in:
     * they can be called with the signed-in person, or with nothing.
     *
     * @param  ReflectionClass<object>  $class
     * @param  list<string>  $missing
     * @return array<string, ReflectionClass<object>>
     */
    private function combinedMethods(ReflectionClass $class, array $missing): array
    {
        $combined = [];
        foreach (array_intersect_key(self::IMPERSONATION_METHODS, array_flip($missing)) as $methods) {
            foreach ($methods as $method) {
                $owner = $this->supplier($class, $method);
                if (! $owner instanceof ReflectionClass) {
                    continue;
                }

                $own = $owner->getMethod($method);
                if ($own->isStatic()) {
                    continue;
                }

                if ($own->getNumberOfRequiredParameters() > ($this->takesActor($own) ? 1 : 0)) {
                    continue;
                }

                $combined[$method] = $owner;
            }
        }

        return $combined;
    }

    /** Whether the application's own `canBeImpersonated()` can be passed the person asking, who may be unknown. */
    private function takesActor(ReflectionMethod $own): bool
    {
        $parameter = $own->getParameters()[0] ?? null;
        $type = $parameter?->getType();

        return $own->getName() === 'canBeImpersonated' && $parameter !== null && ! $parameter->isPassedByReference()
            && ($type === null || ($type instanceof ReflectionNamedType && $type->allowsNull()
                && ($type->getName() === 'mixed' || is_a(Authenticatable::class, $type->getName(), true) || is_a($type->getName(), Authenticatable::class, true))));
    }

    /**
     * The method that allows only what both Capell and the application allow.
     *
     * @return list<string>
     */
    private function combinedMethodLines(ReflectionMethod $own): array
    {
        $method = $own->getName();
        $asked = $method === 'canBeImpersonated';

        return [
            '    // ' . __('capell-core::install.user_model.both'),
            '    public function ' . $method . '(' . ($asked ? '?\\' . Authenticatable::class . ' $actor = null' : '') . '): bool',
            '    {',
            '        return $this->capell' . ucfirst($method) . '(' . ($asked ? '$actor' : '') . ')'
                . ' && $this->own' . ucfirst($method) . '(' . ($this->takesActor($own) ? '$actor' : '') . ');',
            '    }',
        ];
    }

    /**
     * The trait the class takes the method from. Naming one it already passed over is an error too.
     *
     * @param  ReflectionClass<object>  $class
     * @return ReflectionClass<object>|null
     */
    private function supplier(ReflectionClass $class, string $method): ?ReflectionClass
    {
        return array_find($class->getTraits(), fn (ReflectionClass $trait): bool => $this->suppliesMethod($trait, $class, $method));
    }

    /**
     * Whether the class took the method from the trait, rather than from another one or by writing its own.
     *
     * @param  ReflectionClass<object>  $trait
     * @param  ReflectionClass<object>  $class
     */
    private function suppliesMethod(ReflectionClass $trait, ReflectionClass $class, string $method): bool
    {
        if (! $trait->hasMethod($method) || ! $class->hasMethod($method)) {
            return false;
        }

        $supplied = $trait->getMethod($method);
        $used = $class->getMethod($method);

        return ! $supplied->isAbstract()
            && $supplied->getFileName() === $used->getFileName()
            && $supplied->getStartLine() === $used->getStartLine();
    }
}
