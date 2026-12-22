<?php

declare(strict_types=1);

namespace Capell\Core\Actions\Install;

use Capell\Core\Data\Install\UserModelInstructionsData;
use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Support\Install\Patches\UserModelPatch;
use Capell\Core\Support\Patching\PatchStatus;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use PhpToken;
use ReflectionClass;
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

        $missing = array_values(array_filter(UserModelPatch::ADMIN_TRAITS, static fn (string $trait): bool => ! isset($traits[$trait])));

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
        $body = array_map(static fn (string $trait): string => '    use \\' . $trait . ';', $logs ? $missing : [...$missing, UserModelPatch::LOGGING_TRAIT]);
        if (! $logs) {
            array_push($body, '', ...array_map(
                static fn (string $line): string => $line === '' ? '' : '    ' . $line,
                explode("\n", UserModelPatch::activitylogOptionsMethod()),
            ));
        }

        return $body === [] ? [] : ['', (string) __('capell-core::install.user_model.body'), '', ...$body];
    }
}
