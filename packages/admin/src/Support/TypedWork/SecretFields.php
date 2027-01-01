<?php

declare(strict_types=1);

namespace Capell\Admin\Support\TypedWork;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Passwords, tokens and keys are not kept with what somebody typed: a kept form is stored as it is, for weeks.
 * A field is one of them when it hides what is typed, or when its name says so.
 */
final class SecretFields
{
    private const string NAMES = '/(^|_)(password|passphrase|secret|token|api_?key|private_key|access_key)(_confirmation)?$/';

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    public static function leftOut(array $form, ?Schema $schema): array
    {
        Arr::forget($form, self::paths($form, $schema));

        return $form;
    }

    /**
     * Kept work that is continued has no secrets in it, so those of the open form stay: saving would clear them otherwise.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    public static function putBack(array $state, array $current, ?Schema $schema): array
    {
        foreach (self::paths($current, $schema) as $path) {
            $holder = Str::contains($path, '.') ? Arr::get($state, Str::beforeLast($path, '.')) : $state;

            // A block that was deleted in the kept work does not come back for its secret.
            if (is_array($holder) && ! Arr::has($state, $path)) {
                Arr::set($state, $path, Arr::get($current, $path));
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $form
     * @return list<string>
     */
    private static function paths(array $form, ?Schema $schema): array
    {
        $paths = self::named($form);
        $start = (string) $schema?->getStatePath();

        foreach ($schema?->getFlatComponents(withActions: false, withHidden: true) ?? [] as $field) {
            if ($field instanceof TextInput && $field->isPassword()) {
                $paths[] = Str::after((string) $field->getStatePath(), $start === '' ? '' : $start . '.');
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function named(array $values, string $start = ''): array
    {
        $paths = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $paths = [...$paths, ...self::named($value, $start . $key . '.')];
            } elseif (is_string($key) && preg_match(self::NAMES, Str::snake($key)) === 1) {
                $paths[] = $start . $key;
            }
        }

        return $paths;
    }
}
