<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Pages\Actions;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Contracts\Themes\ThemePreviewRendererInterface;
use Capell\Core\Models\Page;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Component;
use Override;

/**
 * "Preview": the page as it would look with this person's changes, in a new tab. Shown to people who may edit
 * the page, as the preview itself requires, whether or not visitors can see the page yet.
 *
 * The signed preview route is Page-specific, so this action only applies to
 * core Page records. Resources that inherit EditPage for a different model
 * (e.g. the Blog Article resource) pass that model in as $record; the
 * instanceof guard hides the action there instead of throwing a TypeError.
 */
class PreviewDraftPageHeaderAction extends Action
{
    /**
     * Browsers only let a click open a tab, so it opens at once and is sent to the preview when the
     * server has the changes.
     */
    private const string OPEN_PREVIEW = <<<'JS'
        const tab = window.open('', '_blank')
        if (tab) tab.opener = null
        $wire.previewPage().then(
            (url) => url ? (tab ?? window).location.assign(url) : tab?.close(),
            () => tab?.close(),
        )
        JS;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::button.preview'))
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn (Model $record): bool => $record instanceof Page
                && ! $record->trashed()
                && ($record->isPending() || (int) ($record->getAttributes()['workspace_id'] ?? 0) === 0)
                && Route::has('capell.admin.preview-page')
                // Without the Frontend package nothing here can draw the page.
                && app()->bound(ThemePreviewRendererInterface::class)
                && Gate::allows('update', $record))
            ->disabled(fn (Component $livewire): bool => $livewire instanceof EditPage && ! $livewire->canPreviewLanguage())
            ->tooltip(fn (Component $livewire): string => $livewire instanceof EditPage && ! $livewire->canPreviewLanguage()
                ? __('capell-admin::page_journey.preview_needs_save')
                : __('capell-admin::page_journey.preview_changes'))
            ->alpineClickHandler(self::OPEN_PREVIEW);
    }

    #[Override]
    public static function getDefaultName(): ?string
    {
        return 'previewDraftPage';
    }
}
