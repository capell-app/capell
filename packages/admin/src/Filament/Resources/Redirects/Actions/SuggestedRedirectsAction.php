<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects\Actions;

use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Data\Redirects\RedirectTargetSuggestionData;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Override;

/**
 * The Redirects page header action that opens the suggested redirects list in a modal, with the
 * number of missing addresses visitors still reach as its badge. Hidden from people who cannot
 * create redirects.
 */
final class SuggestedRedirectsAction extends Action
{
    public const string NAME = 'suggestedRedirects';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::redirect_suggestions.action'))
            ->icon(Heroicon::OutlinedLightBulb)
            ->color('gray')
            ->visible(static fn (): bool => SuggestedRedirectsTable::canUse())
            ->badge(static function (): ?int {
                $count = count(SuggestedRedirectsTable::suggestions());

                return $count > 0 ? $count : null;
            })
            ->badgeColor('warning')
            ->modalHeading(__('capell-admin::redirect_suggestions.heading'))
            ->modalDescription(__('capell-admin::redirect_suggestions.description'))
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(static fn (): View => view('capell-admin::filament.redirects.suggested-redirects-modal'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::redirect_suggestions.close'));
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return self::NAME;
    }

    /** The banner above the redirects list, or nothing when there is nothing to suggest. */
    public static function banner(): ?View
    {
        $suggestions = SuggestedRedirectsTable::suggestions();

        if ($suggestions === []) {
            return null;
        }

        return view('capell-admin::filament.redirects.suggested-redirects-banner', [
            'count' => count($suggestions),
            'matched' => count(array_filter($suggestions, static fn (RedirectSuggestionData $suggestion): bool => $suggestion->suggestion instanceof RedirectTargetSuggestionData)),
        ]);
    }
}
