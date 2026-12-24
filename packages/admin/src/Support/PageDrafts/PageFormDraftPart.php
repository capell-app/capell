<?php

declare(strict_types=1);

namespace Capell\Admin\Support\PageDrafts;

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Contracts\PageDrafts\PageDraftPart;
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
        $live = PageSavedState::of($record, lock: true);

        return $live->isNewerThan($part, null) ? [$live->version . '-' . $live->savedAt => $this->name()] : [];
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
}
