<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Editor;

use Capell\Admin\Actions\Links\BuildLinkablePagesQueryAction;
use Capell\Admin\Actions\Links\ResolveTypedLinkAction;
use Capell\Admin\Actions\Links\SearchPageLinksAction;
use Capell\Admin\Data\Links\PageLinkData;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\RichEditor\Actions\LinkAction;
use Filament\Forms\Components\RichEditor as FilamentRichEditor;
use Filament\Forms\Components\RichEditor\EditorCommand;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The text box's link box: find a page of this site by its title, or type an address and
 * be told before it is added when it would not work.
 *
 * Filament's own box also offers "Open in new tab". It is left out because the public page
 * decides that itself: links to other sites open in a new tab and links within the site do not.
 */
final class LinkBox
{
    public static function make(): Action
    {
        return LinkAction::make()
            ->modalHeading(static fn (array $arguments): string => self::isNew($arguments)
                ? (string) __('capell-admin::link_box.add_heading')
                : (string) __('capell-admin::link_box.edit_heading'))
            ->modalSubmitActionLabel(static fn (array $arguments): string => self::isNew($arguments)
                ? (string) __('capell-admin::link_box.add')
                : (string) __('capell-admin::link_box.save'))
            ->schema(static fn (array $arguments, FilamentRichEditor $component): array => self::fields($component, self::isNew($arguments)))
            ->after(static fn (array $arguments, array $data, FilamentRichEditor $component) => self::carryOnBehindLink($arguments, $data, $component));
    }

    /**
     * Filament leaves the linked words selected and the toolbar button in focus, so the next words typed replace them.
     * The cursor goes behind the link instead, and what is typed there is not part of it.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $data
     */
    private static function carryOnBehindLink(array $arguments, array $data, FilamentRichEditor $editor): void
    {
        $selection = $arguments['editorSelection'] ?? null;

        // Only words that were selected: a cursor inside a link being changed stays where it is.
        if (blank($data['url'] ?? null) || ($selection['type'] ?? null) !== 'text' || $selection['anchor'] === $selection['head']) {
            return;
        }

        $end = max($selection['anchor'], $selection['head']);

        $editor->runCommands(
            [EditorCommand::make('focus'), EditorCommand::make('unsetMark', arguments: ['link'])],
            editorSelection: ['type' => 'text', 'anchor' => $end, 'head' => $end],
        );

        // When the box closes, Filament gives the focus back to the toolbar button. It is passed on to the words then.
        $editor->getLivewire()->js(<<<'JS'
            const passOn = ({ target }) => {
                const words = target.matches?.('[data-rich-editor-tool="link"]')
                    ? target.closest('.fi-fo-rich-editor')?.querySelector('.tiptap')
                    : null

                if (words) {
                    document.removeEventListener('focusin', passOn)
                    words.focus({ preventScroll: true })
                }
            }
            document.addEventListener('focusin', passOn)
            setTimeout(() => document.removeEventListener('focusin', passOn), 3000)
            JS);
    }

    /** @return array<Component> */
    private static function fields(FilamentRichEditor $editor, bool $isNew): array
    {
        $siteId = self::siteId($editor);
        $languageId = self::idAround($editor, 'language_id');

        return [
            ...($siteId === null ? [] : [self::pageSearch($siteId, $languageId)]),
            TextInput::make('url')
                ->label($siteId === null ? __('capell-admin::link_box.address') : __('capell-admin::link_box.address_or'))
                ->helperText($isNew ? __('capell-admin::link_box.address_help') : __('capell-admin::link_box.address_help_edit'))
                ->autocomplete(false)
                ->autocapitalize(false)
                ->required($isNew)
                ->markAsRequired(false)
                ->validationMessages(['required' => __('capell-admin::link_box.address_required')])
                ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($siteId, $languageId): void {
                    $problem = ResolveTypedLinkAction::run((string) $value, $siteId, $languageId)->problem;

                    if ($problem !== null) {
                        $fail($problem);
                    }
                })
                ->dehydrateStateUsing(static fn (?string $state): ?string => blank($state)
                    ? null
                    : ResolveTypedLinkAction::run($state, $siteId, $languageId)->address),
            Hidden::make('shouldOpenInNewTab'),
        ];
    }

    private static function pageSearch(int $siteId, ?int $languageId): Select
    {
        $options = static fn (string $search = ''): array => collect(SearchPageLinksAction::run($search, $siteId, $languageId))
            ->mapWithKeys(static fn (PageLinkData $link): array => [$link->pageId => self::pageLabel($link)])
            ->all();
        $find = static function (mixed $pageId) use ($siteId, $languageId): ?PageLinkData {
            $page = is_numeric($pageId) ? BuildLinkablePagesQueryAction::run($siteId, $languageId)->find((int) $pageId) : null;

            return $page instanceof Page ? PageLinkData::fromLinkablePage($page) : null;
        };

        return Select::make('page')
            ->label(__('capell-admin::link_box.page'))
            ->placeholder(__('capell-admin::link_box.page_placeholder'))
            ->noSearchResultsMessage(__('capell-admin::link_box.page_none'))
            ->searchable()
            ->searchDebounce(300)
            ->options(static fn (): array => $options())
            ->getSearchResultsUsing(static fn (string $search): array => $options($search))
            ->getOptionLabelUsing(static function (mixed $value) use ($find): ?string {
                $link = $find($value);

                return $link instanceof PageLinkData ? self::pageLabel($link) : null;
            })
            ->live()
            ->afterStateUpdated(static function (mixed $state, Set $set) use ($find): void {
                $link = $find($state);

                if ($link instanceof PageLinkData) {
                    $set('url', $link->address);
                }
            })
            ->dehydrated(false);
    }

    private static function pageLabel(PageLinkData $link): string
    {
        $shown = ['title' => $link->title, 'address' => $link->address];

        return $link->isLive
            ? (string) __('capell-admin::link_box.page_option', $shown)
            : (string) __('capell-admin::link_box.page_option_not_live', $shown);
    }

    /** @param  array<string, mixed>  $arguments */
    private static function isNew(array $arguments): bool
    {
        return blank($arguments['url'] ?? null);
    }

    /** The site being edited, or the only one the person has. */
    private static function siteId(FilamentRichEditor $editor): ?int
    {
        $siteId = self::idAround($editor, 'site_id');

        if ($siteId === null) {
            $record = $editor->getRecord();
            $siteId = $record instanceof Model && is_numeric($record->getAttribute('site_id')) ? (int) $record->getAttribute('site_id') : null;
        }

        if ($siteId !== null) {
            return SiteAccess::current()->canSiteId($siteId) ? $siteId : null;
        }

        $sites = SiteAccess::current()->query(Site::class)->limit(2)->pluck((new Site)->getKeyName());

        return $sites->count() === 1 ? (int) $sites->first() : null;
    }

    /** The nearest value of a field in the form around the text box, looking outwards from it. */
    private static function idAround(FilamentRichEditor $editor, string $field): ?int
    {
        $path = (string) $editor->getStatePath();

        while (str_contains($path, '.')) {
            $path = Str::beforeLast($path, '.');
            $value = data_get($editor->getLivewire(), $path . '.' . $field);

            if (is_numeric($value)) {
                return (int) $value;
            }
        }

        return null;
    }
}
