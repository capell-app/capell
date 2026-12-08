<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Livewire;

use Capell\Core\Actions\Redirects\CreateSuggestedRedirectsAction;
use Capell\Core\Actions\Redirects\DismissRedirectSuggestionAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Actions\Redirects\SuggestRedirectTargetAction;
use Capell\Core\Data\Redirects\CreateSuggestedRedirectsResultData;
use Capell\Core\Data\Redirects\RedirectSuggestionData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Select;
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
 * The suggested redirects list on the Redirects page: missing addresses visitors still reach,
 * with the published page recommended for each. Editors can create the recommended redirects
 * together, send one address to a page of their choosing, or dismiss a suggestion for good.
 *
 * Shown to people who may create redirects, for the sites they may use.
 */
final class SuggestedRedirectsTable extends Component implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    /** @var array<int, Site>|null */
    private ?array $sites = null;

    public static function canUse(): bool
    {
        return Gate::allows('create', PageUrl::class);
    }

    /**
     * The suggestions for the signed-in person's sites.
     *
     * @return list<RedirectSuggestionData>
     */
    public static function suggestions(): array
    {
        if (! self::canUse()) {
            return [];
        }

        $siteIds = SiteAccess::current()->query(Site::class)->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();

        return resolve(ListRedirectSuggestionsAction::class)->execute(array_values($siteIds));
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
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->checkIfRecordIsSelectableUsing(static fn (array $record): bool => $record['target_url'] !== null)
            ->columns([
                TextColumn::make('url')
                    ->label(__('capell-admin::redirect_suggestions.missing_address'))
                    ->description(fn (array $record): ?string => count($this->sites()) > 1 ? $record['site_label'] : null)
                    ->wrap(),
                TextColumn::make('hits')
                    ->label(__('capell-admin::redirect_suggestions.hits'))
                    ->numeric(),
                TextColumn::make('last_seen_on')
                    ->label(__('capell-admin::redirect_suggestions.last_seen'))
                    ->date()
                    ->placeholder(__('capell-admin::redirect_suggestions.not_known')),
                TextColumn::make('target_url')
                    ->label(__('capell-admin::redirect_suggestions.suggested_page'))
                    ->placeholder(__('capell-admin::redirect_suggestions.no_match'))
                    ->wrap(),
                TextColumn::make('confidence')
                    ->label(__('capell-admin::redirect_suggestions.match'))
                    ->formatStateUsing(static fn (?int $state): string => $state === null ? '' : __('capell-admin::redirect_suggestions.confidence', ['percent' => $state]))
                    ->badge()
                    ->color(static fn (?int $state): string => match (true) {
                        $state === null => 'gray',
                        $state >= 85 => 'success',
                        $state >= 65 => 'warning',
                        default => 'gray',
                    })
                    ->description(static fn (array $record): ?string => $record['reason'])
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->recordActions([
                Action::make('chooseTarget')
                    ->label(__('capell-admin::redirect_suggestions.choose_page'))
                    ->icon(Heroicon::OutlinedArrowUturnRight)
                    ->modalHeading(fn (array $record): string => __('capell-admin::redirect_suggestions.choose_page_heading', ['url' => $record['url']]))
                    ->modalDescription(__('capell-admin::redirect_suggestions.choose_page_description'))
                    ->modalSubmitActionLabel(__('capell-admin::redirect_suggestions.create_redirect'))
                    ->fillForm(static fn (array $record): array => ['target_url' => $record['target_url']])
                    ->schema(fn (array $record): array => [
                        Select::make('target_url')
                            ->label(__('capell-admin::redirect_suggestions.destination_page'))
                            ->helperText(__('capell-admin::redirect_suggestions.destination_page_help'))
                            ->searchable()
                            ->required()
                            ->getSearchResultsUsing(fn (string $search): array => $this->publishedAddresses($record, $search))
                            ->getOptionLabelUsing(static fn (?string $value): ?string => $value)
                            ->options(fn (): array => $this->publishedAddresses($record, (string) $record['target_url']))
                            ->in(fn (): array => array_keys($this->publishedAddresses($record))),
                    ])
                    ->action(function (array $record, array $data): void {
                        $this->authorizeUse();

                        $this->notify(resolve(CreateSuggestedRedirectsAction::class)->execute([[
                            'site_id' => $record['site_id'],
                            'language_id' => $record['language_id'],
                            'url' => $record['url'],
                            'target_url' => (string) $data['target_url'],
                        ]]));
                    }),
                Action::make('dismiss')
                    ->label(__('capell-admin::redirect_suggestions.dismiss'))
                    ->icon(Heroicon::OutlinedEyeSlash)
                    ->color('gray')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => __('capell-admin::redirect_suggestions.dismiss_heading', ['url' => $record['url']]))
                    ->modalDescription(__('capell-admin::redirect_suggestions.dismiss_description'))
                    ->modalSubmitActionLabel(__('capell-admin::redirect_suggestions.dismiss'))
                    ->action(function (array $record): void {
                        $this->authorizeUse();

                        resolve(DismissRedirectSuggestionAction::class)->execute($record['site_id'], $record['language_id'], $record['url'], is_numeric(auth()->id()) ? (int) auth()->id() : null);

                        Notification::make()
                            ->success()
                            ->title(__('capell-admin::redirect_suggestions.dismissed', ['url' => $record['url']]))
                            ->send();

                        $this->refreshAfterChange();
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('createRedirects')
                    ->label(__('capell-admin::redirect_suggestions.create_redirects'))
                    ->icon(Heroicon::OutlinedArrowUturnRight)
                    ->requiresConfirmation()
                    ->modalHeading(__('capell-admin::redirect_suggestions.create_redirects_heading'))
                    ->modalDescription(__('capell-admin::redirect_suggestions.create_redirects_description'))
                    ->modalSubmitActionLabel(__('capell-admin::redirect_suggestions.create_redirects'))
                    ->action(function (Collection $records): void {
                        $this->authorizeUse();

                        $this->notify(resolve(CreateSuggestedRedirectsAction::class)->execute(array_values($records
                            ->filter(static fn (array $record): bool => $record['target_url'] !== null)
                            ->map(static fn (array $record): array => [
                                'site_id' => $record['site_id'],
                                'language_id' => $record['language_id'],
                                'url' => $record['url'],
                                'target_url' => (string) $record['target_url'],
                            ])
                            ->all())));
                    }),
            ]);
    }

    public function render(): View
    {
        return view('capell-admin::livewire.suggested-redirects-table');
    }

    /**
     * @return array<string, array{site_id: int, language_id: int, url: string, hits: int, last_seen_on: string|null, target_url: string|null, confidence: int|null, reason: string|null, site_label: string}>
     */
    private function records(): array
    {
        $records = [];
        $sites = $this->sites();

        foreach (self::suggestions() as $suggestion) {
            $records[$suggestion->key()] = [
                ...$suggestion->toArray(),
                'site_label' => (string) ($sites[$suggestion->siteId]->name ?? ''),
            ];
        }

        return $records;
    }

    /** @return array<int, Site> */
    private function sites(): array
    {
        return $this->sites ??= SiteAccess::current()->query(Site::class)->get()->keyBy('id')->all();
    }

    /**
     * The published addresses the record's site and language could redirect to, as options.
     *
     * @param  array<string, mixed>  $record  a table record, with its site_id and language_id
     * @return array<string, string>
     */
    private function publishedAddresses(array $record, ?string $search = null): array
    {
        $site = $this->sites()[(int) $record['site_id']] ?? null;
        $language = Language::query()->find((int) $record['language_id']);

        if (! $site instanceof Site || ! $language instanceof Language) {
            return [];
        }

        $addresses = resolve(SuggestRedirectTargetAction::class)->publishedAddresses($site, $language);

        if ($search !== null) {
            $addresses = array_slice(array_values(array_filter(
                $addresses,
                static fn (string $address): bool => $search === '' || str_contains(mb_strtolower($address), mb_strtolower($search)),
            )), 0, 50);
        }

        return array_combine($addresses, $addresses);
    }

    private function authorizeUse(): void
    {
        abort_unless(self::canUse(), 403);
    }

    private function notify(CreateSuggestedRedirectsResultData $result): void
    {
        $skipped = array_map(
            static fn (array $item): string => $item['url'] . ': ' . $item['reason'],
            $result->skipped,
        );

        $notification = Notification::make()
            ->status($result->created === [] ? 'warning' : 'success')
            ->title(trans_choice('capell-admin::redirect_suggestions.created', count($result->created), ['count' => count($result->created)]));

        // Addresses left out stay on screen until closed, so their reasons can be read.
        if ($skipped !== []) {
            $notification
                ->body(trans_choice('capell-admin::redirect_suggestions.skipped', count($skipped), ['count' => count($skipped)]) . "\n" . implode("\n", $skipped))
                ->persistent();
        }

        $notification->send();

        $this->refreshAfterChange();
    }

    private function refreshAfterChange(): void
    {
        $this->deselectAllTableRecords();
        $this->flushCachedTableRecords();
        // The Redirects page behind the modal lists the new redirects and the new count.
        $this->dispatch('refresh-page');
    }
}
