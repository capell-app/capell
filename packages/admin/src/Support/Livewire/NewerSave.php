<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Livewire;

use Capell\Admin\Actions\Pages\ResolveContentLockHolderNameAction;
use Capell\Admin\Support\Publishing\ScheduleTime;
use Capell\Core\Support\Dates\DisplayDate;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Who saved what a form has open after it was opened, and when. */
final readonly class NewerSave
{
    /** The message that a save waits for an answer. The form takes it away once it is saved. */
    public const string MESSAGE = 'newer-save';

    private const int REMEMBERED_DAYS = 7;

    private function __construct(
        private ?Authenticatable $person,
        private ?DateTimeInterface $at,
        private ?Model $record = null,
    ) {}

    public static function by(?Authenticatable $person, ?DateTimeInterface $at): self
    {
        return new self($person, $at);
    }

    /**
     * @param  string  $stored  what StoredRecord::state() says of the record now
     * @param  int  $openedAt  when the form was opened, as a timestamp
     */
    public static function of(Model $record, string $stored, int $openedAt): self
    {
        $noted = Cache::get(self::key($record));

        // The form that was saved left its name with what it saved, so nobody is named for what a program did after it.
        if (is_array($noted) && ($noted['stored'] ?? null) === $stored) {
            return new self(self::person($noted['by'] ?? null), CarbonImmutable::parse($noted['at'] ?? null), $record);
        }

        $latest = StoredRecord::latest($record);
        $at = $latest->hasAttribute('updated_at') ? $latest->getAttribute('updated_at') : null;

        // What changed can be something that has no time of its own, such as the permissions of a role.
        return $at instanceof DateTimeInterface && $at->getTimestamp() >= $openedAt
            ? new self(self::person($latest->hasAttribute('updated_by') ? $latest->getAttribute('updated_by') : null), $at, $record)
            : new self(null, null, $record);
    }

    /** Leaves the name of the signed-in person with what they saved. */
    public static function note(Model $record, string $stored): void
    {
        if (Auth::id() !== null) {
            Cache::put(self::key($record), ['by' => Auth::id(), 'at' => now()->toIso8601String(), 'stored' => $stored], now()->addDays(self::REMEMBERED_DAYS));
        }
    }

    /**
     * What the form calls these fields. A row of a list is named by the field it is in.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    public static function labels(Schema $form, array $fields): array
    {
        $labels = [];

        foreach ($form->getFlatFields(withHidden: true) as $component) {
            $label = $component->getLabel();
            $labels[(string) $component->getStatePath()] = trim(strip_tags($label instanceof Htmlable ? $label->toHtml() : (string) $label));
        }

        $named = array_map(static function (string $field) use ($form, $labels): string {
            for ($place = $form->getStatePath() . '.' . $field; str_contains($place, '.'); $place = Str::beforeLast($place, '.')) {
                if (filled($labels[$place] ?? null)) {
                    return $labels[$place];
                }
            }

            return '';
        }, $fields);

        return array_values(array_unique(array_filter($named)));
    }

    /**
     * Says that the form is not saved yet, and why.
     *
     * @param  list<string>  $fields  the names of the fields both changed
     */
    public function ask(string $id, array $fields, string $url, ?Action $saveMine = null): Notification
    {
        return Notification::make($id)
            ->warning()
            ->title($this->title())
            ->body($fields === []
                ? __('capell-admin::message.newer_form_save_kept')
                : __('capell-admin::message.newer_form_save_body', ['fields' => implode(', ', $fields)]))
            ->actions(array_values(array_filter([
                Action::make('seeNewerSave')
                    ->label(__('capell-admin::button.see_newer_save'))
                    ->button()
                    // What is typed here stays on this page.
                    ->url($url, shouldOpenInNewTab: true),
                $saveMine?->label(__('capell-admin::button.save_mine_anyway'))->button()->color('gray'),
            ])))
            ->persistent();
    }

    private static function person(mixed $id): ?Authenticatable
    {
        return is_int($id) || is_string($id) ? Auth::getProvider()->retrieveById($id) : null;
    }

    /** By table: not every record has a short name in the morph map, and one without must still be saved. */
    private static function key(Model $record): string
    {
        return 'capell-admin.saved-by.' . hash('xxh128', $record->getConnectionName() . '|' . $record->getTable() . '|' . $record->getKey());
    }

    private function title(): string
    {
        $time = DisplayDate::dateTime($this->at, ScheduleTime::zoneFor($this->record));

        return (string) match (true) {
            $time === '' => __('capell-admin::message.newer_form_save_unknown'),
            ! $this->person instanceof Authenticatable => __('capell-admin::message.newer_form_save_at', ['time' => $time]),
            (string) $this->person->getAuthIdentifier() === (string) Auth::id() => __('capell-admin::message.newer_form_save_own', ['time' => $time]),
            default => __('capell-admin::message.newer_form_save', ['name' => ResolveContentLockHolderNameAction::run($this->person), 'time' => $time]),
        };
    }
}
