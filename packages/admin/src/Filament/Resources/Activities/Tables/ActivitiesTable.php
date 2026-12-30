<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Resources\Activities\Tables;

use Capell\Admin\Actions\Activity\BuildActivityChangeSetAction;
use Capell\Admin\Actions\Activity\DeleteActivityLogAction;
use Capell\Admin\Actions\Activity\RevertActivityAction;
use Capell\Admin\Data\Activity\ActivityChangedFieldData;
use Capell\Admin\Data\Activity\ActivityChangeSetData;
use Capell\Admin\Data\Activity\ActivityRevertResultData;
use Capell\Admin\Enums\CapellPermission;
use Capell\Admin\Filament\ListKit\ListKit;
use Capell\Admin\Support\Activity\ActivityChangeDetailsPresenter;
use Capell\Admin\Support\Activity\ActivityPageAccess;
use Capell\Admin\Support\Activity\DefaultActivityDecorator;
use Capell\Admin\Support\Activity\Readable\ReadableChanges;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

final class ActivitiesTable
{
    public const string SOURCE_PEOPLE = 'people';

    public const string SOURCE_SYSTEM = 'system';

    /** The whole Activity screen. One record's activity is a timeline: ActivityHistoryRelationManager. */
    public static function configure(Table $table): Table
    {
        return ListKit::collapsibleFilters($table)
            ->columns([
                TextColumn::make('description')
                    ->label(__('capell-admin::dashboard.activity_change'))
                    ->formatStateUsing(fn (Activity $record): string => self::changeSet($record)->summary)
                    ->searchable(),
                TextColumn::make('subject_type')
                    ->label(__('capell-admin::activity.subject'))
                    ->formatStateUsing(fn (Activity $record): string => self::resourceLabel($record))
                    ->url(fn (Activity $record): ?string => self::changeSet($record)->resource?->url)
                    ->openUrlInNewTab()
                    ->placeholder(__('capell-admin::activity.subject_missing')),
                TextColumn::make('causer.name')
                    ->label(__('capell-admin::dashboard.activity_actor'))
                    ->placeholder(__('capell-admin::dashboard.activity_system'))
                    ->searchable(),
                TextColumn::make('event')
                    ->label(__('capell-admin::activity.event'))
                    ->formatStateUsing(fn (?string $state): ?string => DefaultActivityDecorator::eventLabel($state) ?? $state)
                    ->badge()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(__('capell-admin::table.created_at'))
                    ->since()
                    ->dateTimeTooltip()
                    ->sortable(),
            ])
            ->filters([
                // People first: the system's own entries stay out of the list until asked for.
                SelectFilter::make('source')
                    ->label(__('capell-admin::activity.source'))
                    ->options([
                        self::SOURCE_PEOPLE => __('capell-admin::activity.source_people'),
                        self::SOURCE_SYSTEM => __('capell-admin::activity.tiles.system'),
                    ])
                    ->default(self::SOURCE_PEOPLE)
                    ->selectablePlaceholder(true)
                    ->placeholder(__('capell-admin::activity.source_all'))
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        self::SOURCE_PEOPLE => self::wherePeople($query),
                        self::SOURCE_SYSTEM => self::whereSystem($query),
                        default => $query,
                    }),
                SelectFilter::make('person')
                    ->label(__('capell-admin::activity.person'))
                    ->options(fn (): array => self::personOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where($query->qualifyColumn('causer_id'), $data['value'])
                        : $query),
                SelectFilter::make('area')
                    ->label(__('capell-admin::activity.area'))
                    ->options(fn (): array => self::areaOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where($query->qualifyColumn('subject_type'), $data['value'])
                        : $query),
                Filter::make('today')
                    ->label(__('capell-admin::activity.tiles.today'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => self::whereToday($query)),
                SelectFilter::make('event')
                    ->label(__('capell-admin::activity.event'))
                    ->options(fn (): array => SiteAccess::current()->query(Activity::class)
                        ->whereNotNull('event')
                        ->distinct()
                        ->orderBy('event')
                        ->pluck('event', 'event')
                        ->all()),
            ])
            ->recordActions([
                self::viewDetailsAction(),
                self::deleteActivityAction(),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading(__('capell-admin::activity.no_activities'));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereToday(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('created_at'), '>=', today());
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereMine(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('causer_id'), auth()->id());
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereSystem(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('causer_id'));
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function wherePeople(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('causer_id'));
    }

    public static function viewDetailsAction(): Action
    {
        /** @var view-string $activityDetailsView */
        $activityDetailsView = 'capell-admin::activity.details';

        return Action::make('viewActivity')
            ->label(__('capell-admin::button.view'))
            ->icon('heroicon-o-eye')
            ->modalHeading(__('capell-admin::activity.activity_details'))
            ->modalWidth(Width::ScreenLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('capell-admin::button.close'))
            ->modalContent(function (Activity $record) use ($activityDetailsView): HtmlString {
                throw_unless(SiteAccess::current()->canUseRecord($record) && resolve(ActivityPageAccess::class)->canView($record), AuthorizationException::class);
                $changeSet = self::changeSet($record);

                return new HtmlString(view($activityDetailsView, [
                    'activity' => $record,
                    'changeSet' => $changeSet,
                    'fieldDiffs' => resolve(ActivityChangeDetailsPresenter::class)->fields($changeSet),
                    'readable' => resolve(ReadableChanges::class)->from($changeSet->fields, self::subjectClass($record)),
                ])->render());
            })
            ->modalFooterActions(fn (Activity $record): array => self::modalFooterActions($record));
    }

    /**
     * Puts chosen fields back to what they were before one change.
     *
     * @param  Closure(array<string, mixed>): Activity  $find  The change, from the arguments of the action.
     */
    public static function revertAction(Closure $find): Action
    {
        return Action::make('revertActivity')
            ->label(__('capell-admin::activity.revert_selected'))
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::activity.revert_heading'))
            ->modalDescription(__('capell-admin::activity.revert_description'))
            ->schema(static fn (array $arguments): array => [
                CheckboxList::make('selectedPaths')
                    ->label(__('capell-admin::activity.revert_fields'))
                    ->helperText(__('capell-admin::activity.revert_fields_help'))
                    ->options(self::revertableFieldOptions(self::changeSet($find($arguments))))
                    ->required()
                    ->columns(1),
            ])
            ->action(static function (array $data, array $arguments) use ($find): void {
                $result = RevertActivityAction::run($find($arguments), self::selectedPaths($data));
                $notification = Notification::make('activity-reverted')
                    ->title(__($result->messageKey));

                $skippedFieldsSummary = self::skippedFieldsSummary($result);

                if ($skippedFieldsSummary !== null) {
                    $notification->body($skippedFieldsSummary);
                }

                if ($result->successful) {
                    $notification->success();
                } else {
                    $notification->danger();
                }

                $notification->send();
            });
    }

    public static function canRevert(Activity $record): bool
    {
        return self::mayRevert($record) && self::hasSomethingToRevert($record);
    }

    /** Whether this person may, which is the same for every change of one record. */
    public static function mayRevert(Activity $record): bool
    {
        return self::canRevertActivity() && resolve(ActivityPageAccess::class)->canUpdate($record);
    }

    public static function hasSomethingToRevert(Activity $record): bool
    {
        return self::revertableFieldPaths(self::changeSet($record)) !== [];
    }

    public static function deleteActivityAction(): Action
    {
        return Action::make('deleteActivity')
            ->label(__('capell-admin::button.delete'))
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('capell-admin::activity.delete_heading'))
            ->modalDescription(__('capell-admin::activity.delete_description'))
            ->visible(fn (): bool => self::canDeleteActivity())
            ->action(function (Activity $record): void {
                DeleteActivityLogAction::run($record);

                Notification::make('activity-deleted')
                    ->title(__('capell-admin::activity.deleted'))
                    ->success()
                    ->send();
            });
    }

    public static function changeSet(Activity $activity): ActivityChangeSetData
    {
        $relation = 'capellActivityChangeSet';
        $cachedChangeSet = $activity->relationLoaded($relation) ? $activity->getRelation($relation) : null;

        if ($cachedChangeSet instanceof ActivityChangeSetData) {
            return $cachedChangeSet;
        }

        $cacheKey = 'capell.activity_change_sets';
        $activityKey = self::activityCacheKey($activity);
        $cachedChangeSets = request()->attributes->get($cacheKey, []);
        $requestCachedChangeSet = is_array($cachedChangeSets) ? ($cachedChangeSets[$activityKey] ?? null) : null;

        if ($requestCachedChangeSet instanceof ActivityChangeSetData) {
            $activity->setRelation($relation, $requestCachedChangeSet);

            return $requestCachedChangeSet;
        }

        $changeSet = BuildActivityChangeSetAction::run($activity);
        $activity->setRelation($relation, $changeSet);
        $cachedChangeSets = is_array($cachedChangeSets) ? $cachedChangeSets : [];
        $cachedChangeSets[$activityKey] = $changeSet;
        request()->attributes->set($cacheKey, $cachedChangeSets);

        return $changeSet;
    }

    /** The class of the record that changed, also when the record itself has been deleted since. */
    public static function subjectClass(Activity $activity): string
    {
        $type = (string) $activity->subject_type;

        return Relation::getMorphedModel($type) ?? $type;
    }

    /** @return array<string, string> */
    private static function personOptions(): array
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_subclass_of($userModel, Model::class)) {
            return [];
        }

        $ids = SiteAccess::current()->query(Activity::class)->whereNotNull('causer_id')->distinct()->pluck('causer_id');

        return $userModel::query()->whereKey($ids)->orderBy('name')->pluck('name', (new $userModel)->getKeyName())->all();
    }

    /** @return array<string, string> */
    private static function areaOptions(): array
    {
        $types = SiteAccess::current()->query(Activity::class)->whereNotNull('subject_type')->distinct()->orderBy('subject_type')->pluck('subject_type');
        $options = [];

        foreach ($types as $type) {
            $class = Relation::getMorphedModel((string) $type) ?? (string) $type;
            $options[(string) $type] = Str::headline(class_basename($class));
        }

        return $options;
    }

    /**
     * @return list<Action>
     */
    private static function modalFooterActions(Activity $record): array
    {
        $changeSet = self::changeSet($record);
        $actions = [];

        if ($changeSet->resource?->url !== null) {
            $actions[] = Action::make('openSubject')
                ->label(__('capell-admin::activity.open_resource'))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('gray')
                ->url($changeSet->resource->url, shouldOpenInNewTab: true);
        }

        if (self::canRevert($record)) {
            $actions[] = self::revertAction(static fn (): Activity => $record);
        }

        return $actions;
    }

    private static function activityCacheKey(Activity $activity): string
    {
        $activityKey = $activity->getKey();

        if ($activityKey === null) {
            return 'unsaved:' . spl_object_id($activity);
        }

        return $activity::class . ':' . $activityKey;
    }

    private static function resourceLabel(Activity $activity): string
    {
        return self::changeSet($activity)->resource->label
            ?? __('capell-admin::activity.subject_missing');
    }

    private static function canRevertActivity(): bool
    {
        return CapellAbility::allows(CapellPermission::RevertActivityLog->name());
    }

    private static function canDeleteActivity(): bool
    {
        return CapellAbility::allows(CapellPermission::DeleteActivityLog->name());
    }

    /**
     * @return array<string, string>
     */
    private static function revertableFieldOptions(ActivityChangeSetData $changeSet): array
    {
        $options = [];

        foreach ($changeSet->fields as $field) {
            if (! $field->reversible) {
                continue;
            }

            $options[$field->path] = self::fieldLabel($field);
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    private static function revertableFieldPaths(ActivityChangeSetData $changeSet): array
    {
        return array_keys(self::revertableFieldOptions($changeSet));
    }

    private static function fieldLabel(ActivityChangedFieldData $field): string
    {
        return filled($field->label) ? $field->label : $field->path;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function selectedPaths(array $data): array
    {
        $selectedPaths = $data['selectedPaths'] ?? [];

        if (! is_array($selectedPaths)) {
            return [];
        }

        return array_values(array_filter(
            $selectedPaths,
            fn (mixed $selectedPath): bool => is_string($selectedPath) && $selectedPath !== '',
        ));
    }

    private static function skippedFieldsSummary(ActivityRevertResultData $result): ?string
    {
        $groups = [];

        foreach ($result->skippedFields as $reason => $fields) {
            if ($fields === []) {
                continue;
            }

            $groups[] = __('capell-admin::activity.skipped_fields_group', [
                'reason' => __('capell-admin::activity.skip_reasons.' . $reason),
                'fields' => implode(', ', $fields),
            ]);
        }

        if ($groups === []) {
            return null;
        }

        return __('capell-admin::activity.skipped_fields_summary', [
            'groups' => implode("\n", $groups),
        ]);
    }
}
