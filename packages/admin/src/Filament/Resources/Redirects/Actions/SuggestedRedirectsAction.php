<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Redirects\Actions;

use Capell\Admin\Filament\Livewire\SuggestedRedirectsTable;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Override;

/**
 * The Redirects page's secondary header button, beside the primary Create redirect action, that
 * opens the suggested redirects list in a modal. Hidden from people who cannot create redirects.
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
            ->outlined()
            ->visible(static fn (): bool => SuggestedRedirectsTable::canUse())
            ->modalHeading(__('capell-admin::redirect_suggestions.action'))
            ->modalDescription(__('capell-admin::redirect_suggestions.description'))
            ->modalWidth(Width::FiveExtraLarge)
            ->modalContent(static fn (): View => view('capell-admin::filament.redirects.suggested-redirects-modal'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::redirect_suggestions.close'));
    }

    #[Override]
    public static function getDefaultName(): string
    {
        return self::NAME;
    }
}
