<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Contracts\Media\AdminMediaFieldFactory;
use Capell\Admin\Support\Media\MediaCompositionGuidancePresenter;
use Filament\Forms\Components\Field;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Admin UI entry point around the Admin-owned media field adapter.
 *
 * Existing schemas keep this entry point; the Core Filament-facing contract
 * remains available only as a 1.x compatibility adapter.
 */
final class MediaLibraryFileUpload
{
    public static function make(string $name): Field
    {
        return resolve(AdminMediaFieldFactory::class)->make($name);
    }

    /**
     * For a short form that stands on the record itself and not inside its settings. An upload is kept with the record
     * as before. A package's picker keeps a reference, and a record has room for one in `meta` only. The reference is
     * written on its own, so the settings that the short form does not show stay as they are.
     */
    public static function makeOnRecord(string $name): Field
    {
        $field = self::make($name);

        if ($field->getName() !== $name . '_id') {
            return $field;
        }

        return $field
            ->statePath('meta.' . $field->getName())
            // Without this the label is built from the field name and reads "Image id".
            ->label(Str::headline($name))
            ->dehydrated(false)
            ->saveRelationshipsUsing(static function (Field $component, Model $record): void {
                $chosen = Arr::first($component->getStateToDehydrate($component->getState()));
                $meta = $record->getAttribute('meta');
                $meta = is_array($meta) ? $meta : [];

                if (blank($chosen)) {
                    unset($meta[$component->getName()]);
                } else {
                    $meta[$component->getName()] = $chosen;
                }

                $record->setAttribute('meta', $meta);
                $record->save();
            });
    }

    /**
     * Opt-in variant that shows registered composition guidance and a
     * downloadable template above the upload control.
     */
    public static function makeWithGuidance(string $name, string $guidanceKey): Field
    {
        return resolve(MediaCompositionGuidancePresenter::class)->apply(self::make($name), $guidanceKey);
    }
}
