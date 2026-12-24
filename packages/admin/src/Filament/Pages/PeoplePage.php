<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\Embedded\ChangeCapellRoleAction;
use Capell\Admin\Actions\Embedded\GiveCapellRoleAction;
use Capell\Admin\Actions\Embedded\SwitchDeveloperToolsAction;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Enums\RolePreset;
use Capell\Admin\Support\Embedded\CapellPeople;
use Capell\Admin\Support\Embedded\EmbeddedSiteScope;
use Capell\Admin\Support\Users\CapellRoleRules;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\DeveloperTools;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Models\Contracts\HasName;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Collection as SupportCollection;
use Override;

/**
 * Who uses Capell in a host's panel, and as what. The host's Users and Roles screens stay the host's: this one
 * gives and takes away Capell's own roles only.
 */
final class PeoplePage extends Page implements HasTable
{
    use InteractsWithTable;

    private const string EVERY_SITE = 'every';

    private const int PEOPLE_FOUND = 50;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Users;

    protected static ?string $slug = 'people-and-roles';

    // Declared here, not inherited: Filament's own flag is shared by every page that does not declare one.
    protected static bool $shouldRegisterNavigation = true;

    /** @var Collection<int|string, User>|null */
    private ?Collection $people = null;

    #[Override]
    public static function canAccess(): bool
    {
        return EmbeddedSiteScope::run(static fn (): bool => resolve(CapellRoleRules::class)->managesPeople(auth()->user()));
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::people.navigation_label');
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Users;
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-admin::people.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) ($this->rules()->isOwner(auth()->user())
            ? __('capell-admin::people.subheading_owner')
            : __('capell-admin::people.subheading_administrator'));
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
            Section::make(__('capell-admin::people.tools_only'))
                ->description(__('capell-admin::people.tools_only_description'))
                ->visible(fn (): bool => $this->withToolsOnly() !== [])
                ->schema(fn (): array => array_map(
                    fn (User $person): Section => Section::make($this->nameOfPerson($person))
                        ->description($this->emailOf($person))
                        ->compact()
                        ->headerActions([$this->hideDeveloperToolsAction()->arguments(['person' => $person->getKey()])]),
                    $this->withToolsOnly(),
                )),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->rules()->visibleTo($this->actor())->with('site'))
            ->defaultSort('id')
            ->emptyStateHeading(__('capell-admin::people.empty'))
            ->columns([
                TextColumn::make('person')
                    ->label(__('capell-admin::people.person'))
                    ->state(fn (RoleAssignment $record): string => $this->nameOf($record))
                    ->description(fn (RoleAssignment $record): ?string => $this->emailOf($this->personFor($record)))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereIn(
                        'assignable_id',
                        // Among people with a role only: the application may have any number of accounts that match.
                        $this->matching($search)
                            ->whereKey($this->rules()->visibleTo($this->actor())->distinct()->pluck('assignable_id')->all())
                            ->get()
                            ->map(static fn (User $person): string => (string) $person->getKey())
                            ->all(),
                    )),
                TextColumn::make('template')
                    ->label(__('capell-admin::people.role'))
                    ->badge()
                    ->state(static fn (RoleAssignment $record): string => RolePreset::from($record->template->value)->label()),
                TextColumn::make('site.name')
                    ->label(__('capell-admin::people.site'))
                    ->placeholder(static fn (RoleAssignment $record): string => $record->site_id === null
                        ? (string) __('capell-admin::people.every_site')
                        : (string) __('capell-admin::people.site_gone')),
                TextColumn::make('developer_tools')
                    ->label(__('capell-admin::people.developer_tools'))
                    ->visible(fn (): bool => $this->rules()->isOwner(auth()->user()))
                    ->state(fn (RoleAssignment $record): string => DeveloperTools::switchedOnFor($this->personFor($record))
                        ? (string) __('capell-admin::people.on')
                        : (string) __('capell-admin::people.off')),
            ])
            ->filters([
                SelectFilter::make('template')
                    ->label(__('capell-admin::people.role'))
                    ->options($this->roleLabels()),
            ])
            ->recordActions([
                ActionGroup::make([
                    $this->changeRoleAction(),
                    $this->developerToolsAction(),
                    $this->takeAwayAction(),
                ]),
            ]);
    }

    public function hideDeveloperToolsAction(): Action
    {
        return Action::make('hideDeveloperTools')
            ->label(__('capell-admin::people.developer_tools_off'))
            ->icon(Heroicon::OutlinedCommandLine)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(__('capell-admin::people.developer_tools_off_description'))
            ->visible(fn (): bool => $this->rules()->isOwner(auth()->user()))
            ->action(function (array $arguments): void {
                $person = $this->personModel()->newQuery()->whereKey($arguments['person'] ?? null)->first();

                $this->attempt(function () use ($person): void {
                    throw_unless($person instanceof User, AuthorizationException::class);

                    SwitchDeveloperToolsAction::run($this->actor(), $person, false);
                });
            });
    }

    /** @return list<Action> */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('giveRole')
                ->label(__('capell-admin::people.give'))
                ->icon(Heroicon::OutlinedUserPlus)
                ->modalHeading(__('capell-admin::people.give'))
                ->modalDescription(fn (): string => (string) ($this->rules()->isOwner(auth()->user())
                    ? __('capell-admin::people.give_description_owner')
                    : __('capell-admin::people.give_description_administrator')))
                ->schema([
                    $this->personField(),
                    $this->roleField(),
                    Select::make('site')
                        ->label(__('capell-admin::people.site'))
                        ->options(fn (): array => [
                            ...($this->rules()->isOwner(auth()->user()) ? [self::EVERY_SITE => (string) __('capell-admin::people.every_site')] : []),
                        ] + $this->rules()->sites($this->actor()))
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $person = $this->personModel()->newQuery()->whereKey($data['person'] ?? null)->first();
                    $everySite = ($data['site'] ?? null) === self::EVERY_SITE;
                    $site = $everySite ? null : SiteAccess::forActor($this->actor(), acrossAssignedSites: true)->query(Site::class)->whereKey($data['site'] ?? null)->first();
                    $role = RolePreset::tryFrom((string) ($data['role'] ?? ''));

                    $this->attempt(function () use ($person, $everySite, $site, $role): void {
                        throw_unless($person instanceof User && $role instanceof RolePreset && ($everySite || $site instanceof Site), AuthorizationException::class);

                        GiveCapellRoleAction::run($this->actor(), $person, $role, $site);
                    });
                }),
        ];
    }

    /** @return array<string, string> */
    private function roleLabels(): array
    {
        return collect(RolePreset::cases())->mapWithKeys(static fn (RolePreset $role): array => [$role->value => $role->label()])->all();
    }

    private function roleField(): Radio
    {
        return Radio::make('role')
            ->label(__('capell-admin::people.role'))
            ->options($this->roleLabels())
            ->descriptions(collect(RolePreset::cases())->mapWithKeys(static fn (RolePreset $role): array => [$role->value => $role->description()])->all())
            ->required();
    }

    /** The owner finds anybody with an account. An Administrator chooses among the people already on their sites. */
    private function personField(): Select
    {
        $isOwner = $this->rules()->isOwner(auth()->user());
        $field = Select::make('person')
            ->label(__('capell-admin::people.person'))
            ->searchable()
            ->required();

        if (! $isOwner) {
            return $field->options(fn (): array => $this->labelled($this->personModel()->newQuery()
                ->whereKey($this->rules()->visibleTo($this->actor())->distinct()->pluck('assignable_id')->all())));
        }

        return $field
            ->getSearchResultsUsing(fn (string $search): array => $this->labelled($this->matching($search)))
            ->getOptionLabelUsing(fn (mixed $value): ?string => $this->labelled($this->personModel()->newQuery()->whereKey($value))[$value] ?? null);
    }

    private function changeRoleAction(): Action
    {
        return Action::make('changeRole')
            ->label(__('capell-admin::people.change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (RoleAssignment $record): bool => $this->personFor($record) instanceof User && $this->rules()->mayChange($this->actor(), $record))
            ->modalHeading(fn (RoleAssignment $record): string => (string) __('capell-admin::people.change_heading', ['name' => $this->nameOf($record)]))
            ->fillForm(static fn (RoleAssignment $record): array => ['role' => $record->template->value])
            ->schema([$this->roleField()])
            ->action(function (RoleAssignment $record, array $data): void {
                $role = RolePreset::tryFrom((string) ($data['role'] ?? ''));

                $this->attempt(function () use ($record, $role): void {
                    throw_unless($role instanceof RolePreset, AuthorizationException::class);

                    ChangeCapellRoleAction::run($this->actor(), $record, $role);
                });
            });
    }

    private function takeAwayAction(): Action
    {
        return Action::make('takeAway')
            ->label(__('capell-admin::people.take_away'))
            ->icon(Heroicon::OutlinedUserMinus)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (RoleAssignment $record): bool => $this->rules()->mayTakeAway($this->actor(), $record))
            ->modalHeading(fn (RoleAssignment $record): string => (string) __('capell-admin::people.take_away_heading', ['name' => $this->nameOf($record)]))
            ->modalDescription(__('capell-admin::people.take_away_description'))
            ->action(fn (RoleAssignment $record) => $this->attempt(fn () => ChangeCapellRoleAction::run($this->actor(), $record, null)));
    }

    private function developerToolsAction(): Action
    {
        $isOn = fn (RoleAssignment $record): bool => DeveloperTools::switchedOnFor($this->personFor($record));

        return Action::make('developerTools')
            ->label(static fn (RoleAssignment $record): string => (string) ($isOn($record)
                ? __('capell-admin::people.developer_tools_off')
                : __('capell-admin::people.developer_tools_on')))
            ->icon(Heroicon::OutlinedCommandLine)
            ->requiresConfirmation()
            ->modalDescription(static fn (RoleAssignment $record): string => (string) ($isOn($record)
                ? __('capell-admin::people.developer_tools_off_description')
                : __('capell-admin::people.developer_tools_on_description')))
            ->visible(fn (RoleAssignment $record): bool => $this->rules()->isOwner(auth()->user())
                && $this->personFor($record) instanceof User
                && ! $this->rules()->isAbout($record, $this->actor()))
            ->action(function (RoleAssignment $record) use ($isOn): void {
                $person = $this->personFor($record);

                $this->attempt(function () use ($person, $record, $isOn): void {
                    throw_unless($person instanceof User, AuthorizationException::class);

                    SwitchDeveloperToolsAction::run($this->actor(), $person, ! $isOn($record));
                });
            });
    }

    /** @param  Closure(): mixed  $change */
    private function attempt(Closure $change): void
    {
        try {
            $change();
        } catch (AuthorizationException) {
            Notification::make()->danger()->title(__('capell-admin::people.refused'))->body(__('capell-admin::people.refused_body'))->send();

            return;
        }

        $this->people = null;
        $this->flushCachedTableRecords();
        Notification::make()->success()->title(__('capell-admin::people.saved'))->send();
    }

    /** @return list<User> only the owner sees who has developer tools */
    private function withToolsOnly(): array
    {
        return $this->rules()->isOwner(auth()->user())
            ? array_values(array_filter(CapellPeople::withDeveloperToolsOnly()->all(), static fn (Model $person): bool => $person instanceof User))
            : [];
    }

    private function rules(): CapellRoleRules
    {
        return resolve(CapellRoleRules::class);
    }

    private function actor(): User
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return $actor;
    }

    private function personModel(): User
    {
        return new ($this->actor()::class);
    }

    /** The account behind a role, read once for the whole page of the table. */
    private function personFor(RoleAssignment $assignment): ?User
    {
        $key = (string) $assignment->assignable_id;

        if (! $this->people instanceof Collection || ! $this->people->has($key)) {
            $rows = $this->getTableRecords();
            $shown = collect($rows instanceof SupportCollection ? $rows->all() : $rows->items())->pluck('assignable_id')->push($assignment->assignable_id)->unique()->all();
            /** @var Collection<int|string, User> $people */
            $people = $this->personModel()->newQuery()->whereKey($shown)->get()->keyBy(static fn (User $person): string => (string) $person->getKey());
            $this->people = $people;
        }

        return $this->people->get($key);
    }

    private function nameOf(RoleAssignment $assignment): string
    {
        $person = $this->personFor($assignment);

        return $person instanceof User ? $this->nameOfPerson($person) : (string) __('capell-admin::people.account_gone');
    }

    private function nameOfPerson(User $person): string
    {
        $name = $person instanceof HasName ? Filament::getUserName($person) : $person->getAttribute('name');

        return is_string($name) && $name !== '' ? $name : $this->emailOf($person) ?? (string) $person->getKey();
    }

    private function emailOf(?User $person): ?string
    {
        $email = $person?->getAttribute('email');

        return is_string($email) && $email !== '' ? $email : null;
    }

    /** @return Builder<User> */
    private function matching(string $search): Builder
    {
        $person = $this->personModel();
        $columns = array_intersect(['name', 'email'], $person->getConnection()->getSchemaBuilder()->getColumnListing($person->getTable()));

        return $person->newQuery()
            ->whereAny(array_values($columns), 'like', '%' . addcslashes($search, '%_\\') . '%');
    }

    /**
     * @param  Builder<User>  $people
     * @return array<int|string, string>
     */
    private function labelled(Builder $people): array
    {
        return $people->limit(self::PEOPLE_FOUND)->get()
            ->mapWithKeys(function (User $person): array {
                $name = $this->nameOfPerson($person);
                $email = $this->emailOf($person);

                return [$person->getKey() => $email === null || $email === $name ? $name : sprintf('%s (%s)', $name, $email)];
            })
            ->all();
    }
}
