<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Pages;

use Capell\Admin\Contracts\Pages\PageEditorProvider;
use Capell\Admin\Contracts\Pages\PageWordsEditor;
use Capell\Admin\Data\Pages\OfferedPageEditorData;
use Capell\Admin\Enums\PageOpeningChoice;
use Capell\Admin\Support\Pages\NarrowScreen;
use Capell\Admin\Support\Pages\PageOpeningPreference;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Actions\GetResourceFromBlueprintAction;
use Capell\Core\Enums\PageEditingMode;
use Capell\Core\Models\Page;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Where a click on a page takes the signed-in person: the one place that decides it. A page whose
 * words a package's editor holds opens in that editor when the person may use it. Everything else
 * opens in the page form: a plain text page, a page in the bin, a page with a screen of its own,
 * such as an article, and any page on a window as narrow as a phone. Somebody who chose one of the two
 * for every page gets that one, wherever the editor is offered; see {@see PageOpeningPreference}.
 *
 * Call it only for a page the person may edit. A link that is about the form itself, such as one
 * that opens a page's history, keeps using GetEditPageResourceUrlAction.
 */
final class ResolvePageEditorProviderAction
{
    use AsFake;
    use AsObject;

    /** @return array{url: ?string, edited: bool} */
    public function handle(Page $page): array
    {
        $offer = $this->offer($page);

        return [
            'url' => $offer instanceof OfferedPageEditorData && ! NarrowScreen::isCurrent() && $this->opensInEditor($offer->provider, $page)
                ? $offer->url
                : GetEditPageResourceUrlAction::run($page),
            'edited' => $offer instanceof OfferedPageEditorData && $offer->provider->editedByPerson($page),
        ];
    }

    /** A page just made still needs its details, so it opens in the page form unless the person chose the editor for every page. */
    public function urlAfterCreating(Page $page): ?string
    {
        return $this->choice() === PageOpeningChoice::Editor
            ? $this->handle($page)['url']
            : GetEditPageResourceUrlAction::run($page);
    }

    /**
     * Loads, for all of these pages at once, what the answer is read from, so that no page asks for itself.
     *
     * @param  iterable<array-key, Page>  $pages
     */
    public function prepare(iterable $pages): void
    {
        if ($this->providers() !== []) {
            Collection::make($pages)->loadMissing(['blueprint', 'layout', 'translations']);
        }
    }

    /** The editor that holds this page's words. It comes without an address when the person may not open it for this page. */
    public function wordsEditor(Page $page): ?OfferedPageEditorData
    {
        $editor = $this->offeredWordsEditor($page);

        return $editor?->provider instanceof PageWordsEditor && $editor->provider->holdsWordsOf($page) ? $editor : null;
    }

    /**
     * An editor that can hold words, wherever the words are now. It comes without an address when the person may not open
     * it for this page, a copy that waits in a workspace for example. A page whose form offers no layout has its words in
     * the text boxes, so it gets none.
     */
    public function offeredWordsEditor(Page $page): ?OfferedPageEditorData
    {
        $offer = $this->offer($page);

        if ($offer instanceof OfferedPageEditorData) {
            return $offer->provider instanceof PageWordsEditor ? $offer : null;
        }

        $editor = array_find($this->providers(), static fn (PageEditorProvider $provider): bool => $provider instanceof PageWordsEditor);

        return $editor instanceof PageWordsEditor && $this->mayHaveEditor($page) && PageEditingMode::forPage($page)->showsLayout()
            ? new OfferedPageEditorData($editor, null)
            : null;
    }

    private function offer(Page $page): ?OfferedPageEditorData
    {
        $providers = $this->providers();

        if ($providers === [] || ! $this->mayHaveEditor($page)) {
            return null;
        }

        foreach ($providers as $provider) {
            $url = $provider->urlFor($page);

            if ($url !== null) {
                return new OfferedPageEditorData($provider, $url);
            }
        }

        return null;
    }

    private function mayHaveEditor(Page $page): bool
    {
        if ($page->trashed()) {
            return false;
        }

        $this->prepare([$page]);

        return $this->isListedUnderPages($page);
    }

    private function opensInEditor(PageEditorProvider $provider, Page $page): bool
    {
        return match ($this->choice()) {
            PageOpeningChoice::Editor => true,
            PageOpeningChoice::Form => false,
            null => $this->opensFirst($provider, $page),
        };
    }

    private function choice(): ?PageOpeningChoice
    {
        return resolve(PageOpeningPreference::class)->of(Filament::auth()->user());
    }

    /** An editor that cannot say where the words are opens first for the home page only, as it did before it could be asked. */
    private function opensFirst(PageEditorProvider $provider, Page $page): bool
    {
        return $provider instanceof PageWordsEditor
            ? $provider->holdsWordsOf($page)
            : $page->blueprint?->key === 'home';
    }

    /** Articles, events and other pages with a resource of their own keep that resource's screen. */
    private function isListedUnderPages(Page $page): bool
    {
        try {
            return GetResourceFromBlueprintAction::run($page->blueprint) === GetResourceFromBlueprintAction::run();
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** @return list<PageEditorProvider> */
    private function providers(): array
    {
        return array_values(array_filter(
            iterator_to_array(app()->tagged(PageEditorProvider::TAG), false),
            static fn (mixed $provider): bool => $provider instanceof PageEditorProvider,
        ));
    }
}
