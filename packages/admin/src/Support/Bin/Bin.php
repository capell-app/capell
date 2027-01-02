<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Bin;

use Capell\Admin\Support\Notifications\DeletedRecordsMessage;
use Capell\Core\Models\Contracts\Userstampable;
use Capell\Core\Support\Permissions\RequestReadMemo;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\Resource;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * The bin of pages, articles, saved sections and menus: what is deleted waits there and can be brought back.
 *
 * A package adds its own records in a service provider, `Bin::keeps(Article::class)`, and its list, `Bin::on($table)`.
 */
final class Bin
{
    private const int DAYS = 30;

    /** A hundred years. Far longer numbers run over in the reckoning, and the limit would lie in the future. */
    private const int MOST_DAYS = 36500;

    /** @var array<class-string<Model>, Closure(Model): bool> */
    private array $kept = [];

    /**
     * @param  class-string<Model>  $model
     * @param  (Closure(Model): bool)|null  $isStillNeeded  whether one in the bin must not be cleared away yet, because something uses it
     */
    public static function keeps(string $model, ?Closure $isStillNeeded = null): void
    {
        resolve(self::class)->kept[$model] = $isStillNeeded ?? static fn (Model $record): bool => false;
    }

    /** @return list<class-string<Model>> */
    public static function models(): array
    {
        return array_keys(resolve(self::class)->kept);
    }

    public static function isStillNeeded(Model $record): bool
    {
        return array_any(resolve(self::class)->kept, static fn (Closure $isStillNeeded, string $model): bool => $record instanceof $model && $isStillNeeded($record));
    }

    public static function isKept(Model $record): bool
    {
        return array_any(array_keys(resolve(self::class)->kept), static fn (string $model): bool => $record instanceof $model);
    }

    /** How many days a deleted record is kept. 0 keeps it until somebody deletes it for good. */
    public static function days(): int
    {
        $days = config('capell-admin.bin.days', self::DAYS);

        // "false", or nothing behind the name, switches the clearing off.
        if ($days === false || $days === '') {
            return 0;
        }

        // Anything else that is not a number of days must never shorten the time: "1 month" is not 1 day.
        return (is_int($days) || is_string($days)) && ctype_digit((string) $days) ? min((int) $days, self::MOST_DAYS) : self::DAYS;
    }

    /** Null while nothing is ever cleared away, and below zero when it stayed longer because something uses it. */
    public static function daysLeft(Model $record): ?int
    {
        $deletedAt = CarbonImmutable::make($record->getAttribute('deleted_at'));

        $kind = array_find(self::models(), static fn (string $model): bool => $record instanceof $model);

        if (self::days() === 0 || ! $deletedAt instanceof CarbonImmutable || $kind === null) {
            return null;
        }

        // What was in the bin before this site began to clear it has the full time from then.
        $since = RequestReadMemo::remember(__METHOD__ . $kind, static fn (): string => (string) BinClock::since($kind)?->toIso8601String());
        $since = $since === '' ? CarbonImmutable::instance(Date::now()) : CarbonImmutable::parse($since);

        return max(-1, (int) ceil(Date::now()->diffInDays($deletedAt->max($since)->addDays(self::days()))));
    }

    public static function keptFor(): string
    {
        return self::days() === 0
            ? (string) __('capell-admin::bin.kept')
            : trans_choice('capell-admin::bin.kept_for', self::days(), ['count' => self::days()]);
    }

    /**
     * @template TAction of RestoreAction|RestoreBulkAction
     *
     * @param  TAction  $action
     * @return TAction
     */
    public static function bringsBack(RestoreAction|RestoreBulkAction $action): RestoreAction|RestoreBulkAction
    {
        $isForMany = $action instanceof RestoreBulkAction;

        if (! $isForMany) {
            $action->successNotificationTitle(trans_choice('capell-admin::bin.undone', 1));
        }

        return $action
            ->label($isForMany ? __('capell-admin::bin.bring_back_selected') : __('capell-admin::bin.bring_back'))
            ->modalHeading(static fn (Action $action): string => (string) ($isForMany
                ? __('capell-admin::bin.bring_back_selected')
                : __('capell-admin::bin.bring_back_one', ['name' => $action->getRecordTitle()])))
            ->modalSubmitActionLabel(__('capell-admin::bin.bring_back'));
    }

    /** Puts the way to the bin above a list, and the way out above the bin. The list needs the deleted filter. */
    public static function on(Table $table): Table
    {
        return $table
            // On a phone the buttons would be off the screen, and nothing tells that they are there.
            ->stackedOnMobile(static fn (HasTable $livewire): bool => self::isOpen($livewire))
            ->heading(static fn (HasTable $livewire): ?string => self::isOpen($livewire) ? (string) __('capell-admin::bin.name') : null)
            ->description(static fn (HasTable $livewire): ?string => self::isOpen($livewire) ? self::explanation() : null)
            ->modifyQueryUsing(static fn (Builder $query, HasTable $livewire): Builder => self::isOpen($livewire) && $query->getModel() instanceof Userstampable
                ? $query->with('destroyer')
                : $query)
            ->pushHeaderActions([
                Action::make('bin')
                    ->label(__('capell-admin::bin.name'))
                    ->icon('heroicon-o-trash')
                    ->color('gray')
                    ->link()
                    ->url(static fn (HasTable $livewire): ?string => self::listAddress($livewire, deleted: true))
                    ->visible(static fn (HasTable $livewire): bool => ! self::isOpen($livewire) && self::listAddress($livewire, deleted: true) !== null),
                Action::make('leave-bin')
                    ->label(__('capell-admin::bin.leave'))
                    ->icon('heroicon-o-arrow-left')
                    ->color('gray')
                    ->link()
                    ->url(static fn (HasTable $livewire): ?string => self::listAddress($livewire, deleted: false))
                    ->visible(static fn (HasTable $livewire): bool => self::isOpen($livewire) && self::listAddress($livewire, deleted: false) !== null),
            ]);
    }

    /** Whether the list shows only what was deleted. */
    public static function isOpen(HasTable $livewire): bool
    {
        $value = $livewire->getTableFilterState('trashed')['value'] ?? null;

        return filled($value) && ! (bool) $value;
    }

    private static function explanation(): string
    {
        return self::days() === 0
            ? (string) __('capell-admin::bin.explanation')
            : trans_choice('capell-admin::bin.explanation_days', self::days(), ['count' => self::days()]);
    }

    private static function listAddress(HasTable $livewire, bool $deleted): ?string
    {
        $resource = $livewire instanceof ResourcePage ? $livewire::getResource() : null;

        if ($resource === null || ! is_subclass_of($resource, Resource::class)) {
            return null;
        }

        return $deleted ? DeletedRecordsMessage::url($resource) : $resource::getUrl('index');
    }
}
