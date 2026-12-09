<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Livewire;

use Capell\Core\Actions\Redirects\CreateSuggestedRedirectsAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * The suggested redirects list on the Redirects page: the missing addresses visitors reached
 * most, each with a suggested target, and actions to create those redirects. Shown to people
 * who may create redirects, for the sites they may use.
 */
final class SuggestedRedirectsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public static function canUse(): bool
    {
        return Gate::allows('create', PageUrl::class);
    }

    public function mount(): void
    {
        abort_unless(self::canUse(), 403);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->records())
            ->paginated(false)
            ->emptyStateHeading(__('capell-admin::redirect_suggestions.empty_heading'))
            ->emptyStateDescription(__('capell-admin::redirect_suggestions.empty_description'))
            ->checkIfRecordIsSelectableUsing(static fn (array $record): bool => $record['target_url'] !== null)
            ->columns([
                TextColumn::make('url')->label(__('capell-admin::redirect_suggestions.missing_address'))->wrap(),
                TextColumn::make('hits')->label(__('capell-admin::redirect_suggestions.hits'))->numeric(),
                TextColumn::make('target_url')
                    ->label(__('capell-admin::redirect_suggestions.suggested_target'))
                    ->placeholder(__('capell-admin::redirect_suggestions.no_match'))
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('createRedirect')
                    ->label(__('capell-admin::redirect_suggestions.create_redirect'))
                    ->icon(Heroicon::OutlinedArrowUturnRight)
                    ->visible(static fn (array $record): bool => $record['target_url'] !== null)
                    ->action(fn (array $record): mixed => $this->create([$record])),
            ])
            ->toolbarActions([
                BulkAction::make('createSelected')
                    ->label(__('capell-admin::redirect_suggestions.create_selected'))
                    ->icon(Heroicon::OutlinedArrowUturnRight)
                    ->requiresConfirmation()
                    ->modalDescription(__('capell-admin::redirect_suggestions.create_selected_description'))
                    ->action(fn (Collection $records): mixed => $this->create($records->all())),
            ]);
    }

    public function render(): View
    {
        return view('capell-admin::livewire.suggested-redirects-table');
    }

    /** @return array<string, array{site_id: int, language_id: int, url: string, hits: int, target_url: string|null}> */
    private function records(): array
    {
        $siteIds = array_values(SiteAccess::current()->query(Site::class)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all());
        $records = [];

        foreach (resolve(ListRedirectSuggestionsAction::class)->execute($siteIds) as $suggestion) {
            $records[$suggestion->key()] = [
                'site_id' => $suggestion->siteId,
                'language_id' => $suggestion->languageId,
                'url' => $suggestion->url,
                'hits' => $suggestion->hits,
                'target_url' => $suggestion->targetUrl,
            ];
        }

        return $records;
    }

    /**
     * Creates the records' suggested redirects and reports what was left out.
     *
     * @param  array<array-key, array<string, mixed>>  $records
     */
    private function create(array $records): null
    {
        abort_unless(self::canUse(), 403);

        $redirects = [];

        foreach ($records as $record) {
            if (is_string($record['target_url'] ?? null)) {
                $redirects[] = [
                    'site_id' => (int) $record['site_id'],
                    'language_id' => (int) $record['language_id'],
                    'url' => (string) $record['url'],
                    'target_url' => $record['target_url'],
                ];
            }
        }

        $result = resolve(CreateSuggestedRedirectsAction::class)->execute($redirects);
        $notification = Notification::make()
            ->status($result->created === [] ? 'warning' : 'success')
            ->title(trans_choice('capell-admin::redirect_suggestions.created', count($result->created), ['count' => count($result->created)]));

        // Addresses left out stay on screen until closed, so their reasons can be read.
        if ($result->skipped !== []) {
            $notification
                ->body(implode("\n", array_map(static fn (array $item): string => $item['url'] . ': ' . $item['reason'], $result->skipped)))
                ->persistent();
        }

        $notification->send();

        $this->deselectAllTableRecords();
        $this->flushCachedTableRecords();
        // The Redirects page behind the modal then lists the new redirects.
        $this->dispatch('refresh-page');

        return null;
    }
}
