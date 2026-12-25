<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Site;

use Capell\Core\Actions\CreateSiteAction;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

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
            ->hintAction(
                Action::make('forgetEarlierFooterWords')
                    ->label(__('capell-admin::button.forget_these_words'))
                    ->requiresConfirmation()
                    ->modalDescription(static fn (?Model $record): string => (string) self::earlierWords($record))
                    ->visible(static fn (?Model $record): bool => self::earlierWords($record) !== null)
                    ->action(static function (?Model $record): void {
                        $site = self::site($record);

                        if ($site instanceof Site) {
                            Gate::authorize('update', $site);
                            $site->update(['meta' => Arr::except((array) $site->meta, 'footer_content')]);
                        }
                    }),
            )
            ->rows(2);
    }

    /** An earlier box took words that no page showed. They are named here, and only a person puts them on the site. */
    private static function help(?Model $record): string
    {
        $help = (string) __('capell-admin::generic.footer_copy_info');
        $words = self::earlierWords($record);

        return $words === null
            ? $help
            : $help . ' ' . __('capell-admin::generic.footer_copy_never_shown', ['words' => $words]);
    }

    private static function earlierWords(?Model $record): ?string
    {
        $words = data_get(self::site($record)?->meta, 'footer_content');

        return is_string($words) && trim($words) !== '' ? trim($words) : null;
    }

    private static function site(?Model $record): ?Site
    {
        $site = $record instanceof Translation ? $record->translatable : $record;

        return $site instanceof Site ? $site : null;
    }
}
