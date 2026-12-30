<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Blueprints;

use Capell\Core\Models\Blueprint;

/** The title of every form for a blueprint. It names the type, because the form has no field for it. */
final class BlueprintFormHeading
{
    public static function edit(?Blueprint $blueprint): string
    {
        $type = self::typeLabel($blueprint);

        return $type === null
            ? __('capell-admin::button.edit_blueprint')
            : __('capell-admin::heading.edit_blueprint_of_type', ['type' => $type]);
    }

    /** For a form that does not show the name. */
    public static function editNamed(Blueprint $blueprint): string
    {
        return self::edit($blueprint) . ': ' . $blueprint->name;
    }

    public static function create(mixed $type): string
    {
        return is_string($type) && $type !== ''
            ? __('capell-admin::heading.new_blueprint_of_type', ['type' => BlueprintSubjectOptions::label($type)])
            : __('capell-admin::heading.new_blueprint');
    }

    private static function typeLabel(?Blueprint $blueprint): ?string
    {
        $type = $blueprint?->getRawOriginal('type');

        return is_string($type) && $type !== '' ? BlueprintSubjectOptions::label($type) : null;
    }
}
