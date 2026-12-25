<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Site;

use Capell\Core\Actions\CreateSiteAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Model;

/**
 * The line at the bottom of every public page, for one language. An extension that offers this box
 * itself can check for this class and leave its own out.
 */
final class FooterLineInput
{
    public static function make(): Textarea
    {
        return Textarea::make('footer_copy')
            ->label(__('capell-admin::form.footer_copy'))
            ->default(CreateSiteAction::FOOTER_LINE)
            ->helperText(static fn (?Model $record): string => self::help($record))
            ->rows(2);
    }

    /** An earlier box took words that no page showed. They are named here, and only a person puts them on the site. */
    private static function help(?Model $record): string
    {
        $help = (string) __('capell-admin::generic.footer_copy_info');
        $site = $record instanceof Translation ? $record->translatable : $record;
        $words = $site instanceof Site ? data_get($site->meta, 'footer_content') : null;

        if (! is_string($words) || trim($words) === '') {
            return $help;
        }

        return $help . ' ' . __('capell-admin::generic.footer_copy_never_shown', ['words' => trim($words)]);
    }
}
