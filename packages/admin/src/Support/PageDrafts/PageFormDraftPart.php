<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Support\Pages\RecordSaves;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Models\Contracts\Translatable;
use DateTimeInterface;
use Filament\Resources\Resource;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Livewire\Livewire;
use LogicException;
use Override;

/** What somebody typed in the page form: the page's name, address, words in every language and settings. */
final class PageFormDraftPart implements PageDraftPart
{
    public const string KEY = 'form';

    /** Stored with a form, never part of it: the page's latest recorded version when the form was loaded. */
    public const string VERSION_KEY = '_capell_page_version';

    /** Stored for a record that records no versions, such as an article: when it was last saved. */
    public const string SAVED_AT_KEY = '_capell_record_saved_at';

    /** What a record without versions held then, as a hash. */
    public const string SAVED_STATE_KEY = '_capell_saved_state';

    #[Override]
    public function key(): string
    {
        return self::KEY;
    }

    #[Override]
    public function name(): string
    {
        return (string) __('capell-admin::page_drafts.part_form');
    }

    #[Override]
    public function changedSince(Model $record, array $part): array
    {
        $openedAt = $part[self::VERSION_KEY] ?? null;
        // The newest rows are locked: a plain read in this transaction may show older ones.
        $version = (int) RecordSaves::versionsAfter($record, 0)->orderByDesc('aggregate_version')->lockForUpdate()->value('aggregate_version');

        if (is_int($openedAt) && ($openedAt > 0 || $version > 0)) {
            return $version > $openedAt ? ['version-' . $version => $this->name()] : [];
        }

        $savedAt = $this->savedAt($record);

        return is_int($part[self::SAVED_AT_KEY] ?? null) && $savedAt !== $part[self::SAVED_AT_KEY] ? ['time-' . $savedAt => $this->name()] : [];
    }

    #[Override]
    public function otherPages(Model $record, array $part): array
    {
        return [];
    }

    /** Opens the page form as this person would and saves it, so that every rule of the form holds here too. */
    #[Override]
    public function publish(Model $record, array $part, Authenticatable $actor): void
    {
        $record->loadMissing('blueprint');

        /** @var class-string<resource> $resource */
        $resource = GetResourceFromBlueprintAction::run($record->getRelation('blueprint'));
        $form = Livewire::new(($resource::getPages()['edit'] ?? null)?->getPage() ?? EditPage::class);

        throw_unless($form instanceof EditPage, LogicException::class, sprintf('%s does not edit pages.', $form::class));

        $form->mount($record->getRouteKey());
        $form->writeDraftToPage();
    }

    /** When the record or its text was last saved: a change to the text alone leaves the record's own time as it was. */
    private function savedAt(Model $record): int
    {
        $text = $record instanceof Translatable
            ? $record->translations()->latest('updated_at')->lockForUpdate()->first()?->getAttribute('updated_at')
            : null;

        return max(array_map(static fn (mixed $time): int => $time instanceof DateTimeInterface ? $time->getTimestamp() : 0, [$record->getAttribute('updated_at'), $text]));
    }
}
