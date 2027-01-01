<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Actions\Page;

use Capell\Admin\Actions\Pages\QuickCreatePageAction;
use Capell\Admin\Actions\Pages\ResolvePageCreationSiteAction;
use Capell\Admin\Actions\Pages\ResolvePageJourneyLanguageAction;
use Capell\Admin\Contracts\Extenders\NewPageFormExtender;
use Capell\Admin\Data\Pages\QuickCreatePageData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Pages\PageTypeAccess;
use Capell\Core\Actions\GetEditPageResourceUrlAction;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Permissions\SiteAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Component as LivewireComponent;
use Override;

/**
 * New page: the person gives a title and picks a page type, the page is saved as a draft and the
 * editor opens. Site and language are asked only when there is a choice; where the page sits and
 * everything else is set in the editor. Installed packages may add optional choices, such as a
 * ready-made layout or a menu, through NewPageFormExtender. Used by the pages list and the dashboard.
 */
final class NewPageAction extends Action
{
    /** @var class-string<PageResource>|null */
    private ?string $pageResource = null;

    private bool $isUnderParent = false;

    private ?Closure $siteIdUsing = null;

    private ?Closure $languageIdUsing = null;

    /** @var Collection<int, Site>|null */
    private ?Collection $sitesCache = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::button.new_page'))
            ->icon('heroicon-o-document-plus')
            // With no assigned site or no page type to create, there is nothing a new page could be.
            ->visible(fn (): bool => $this->getPageResource()::canCreate()
                && SiteAccess::current()->allowedSiteIds() !== []
                && $this->pageTypeOptions() !== [])
            ->modalWidth(Width::Medium)
            ->modalHeading(__('capell-admin::button.new_page'))
            ->modalDescription(__('capell-admin::generic.quick_create_page_description'))
            ->modalSubmitActionLabel(__('capell-admin::button.create'))
            ->fillForm(fn (): array => $this->defaults())
            ->schema(fn (): array => $this->fields())
            ->action(function (array $data, self $action, LivewireComponent $livewire): void {
                try {
                    $page = $this->createPage($data);
                } catch (ValidationException $validationException) {
                    Notification::make()
                        ->danger()
                        ->title(__('capell-admin::message.quick_create_page_failed'))
                        ->body(collect($validationException->errors())->flatten()->first())
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('capell-admin::message.page_created', ['title' => $page->name]))
                    ->send();

                $livewire->redirect(GetEditPageResourceUrlAction::run($page));
            });
    }

    public static function getDefaultName(): string
    {
        return 'create';
    }

    /** @param  class-string<PageResource>  $resource */
    public function pageResource(string $resource): static
    {
        $this->pageResource = $resource;

        return $this;
    }

    /**
     * Add sub-page, in the row of a page: the new page goes under that page, on its site and in one of its languages.
     * The form asks for no site then, and offers no type that stands under nothing.
     */
    public function underRecord(): static
    {
        $this->isUnderParent = true;
        $mayCreate = null;

        return $this->label(__('capell-admin::button.add_sub_page'))
            ->icon('heroicon-o-plus')
            ->modalHeading(fn (self $action): string => __('capell-admin::heading.add_sub_page', ['page' => $action->parentPage()?->name]))
            // Asked of $action, not $this: each row draws a copy of this action, and only the copy knows the row's page.
            // Whether sub-pages can be made at all is the same for every row, so the copies share one answer.
            ->visible(function (self $action) use (&$mayCreate): bool {
                $parent = $action->parentPage();

                return $parent instanceof Page
                    && ! $parent->trashed()
                    && $action->getPageResource()::hasPageHierarchy()
                    && ($mayCreate ??= $action->maySubPagesBeCreated())
                    && $action->getPageResource()::canEdit($parent);
            });
    }

    /** The site the form starts on, for example the pages list tab the person is on. */
    public function siteIdUsing(Closure $callback): static
    {
        $this->siteIdUsing = $callback;

        return $this;
    }

    /** The language the form starts on, for example the pages list language filter. */
    public function languageIdUsing(Closure $callback): static
    {
        $this->languageIdUsing = $callback;

        return $this;
    }

    /** @return class-string<PageResource> */
    public function getPageResource(): string
    {
        if ($this->pageResource !== null) {
            return $this->pageResource;
        }

        /** @var class-string<PageResource> $resource */
        $resource = AdminSurfaceLookup::resource(ResourceEnum::Page);

        return $resource;
    }

    /** @param  array<string, mixed>  $data */
    private function createPage(array $data): Page
    {
        $parent = $this->parentPage();
        $types = $this->pageTypeOptions();
        $blueprintId = filled($data['blueprint_id'] ?? null) ? (int) $data['blueprint_id'] : null;

        // Only a type this form offers may be used; a type cannot be smuggled in from elsewhere.
        $siteId = $parent instanceof Page ? (int) $parent->site_id : (int) $data['site_id'];

        if ($blueprintId !== null && (! array_key_exists($blueprintId, $types) || ! PageTypeAccess::allows($blueprintId, $siteId))) {
            $attribute = (string) __('capell-admin::form.page_template');

            throw ValidationException::withMessages(['blueprint_id' => __('validation.in', ['attribute' => $attribute])]);
        }

        // The title doubles as the address; both can be changed in the editor, which opens straight
        // after, and the page stays a draft until it is published there. The turn in the page tree comes before
        // anything is read, so an address somebody else took a moment ago is seen as taken.
        return PageTreeLock::run((new Page)->getConnection(), function () use ($data, $blueprintId, $parent, $siteId): Page {
            $page = QuickCreatePageAction::run(new QuickCreatePageData(
                title: (string) $data['name'],
                slug: null,
                siteId: $siteId,
                languageId: (int) $data['language_id'],
                blueprintId: $blueprintId,
                parentId: $parent?->id,
                publish: false,
            ), $this->getPageResource());

            foreach ($this->extenders() as $extender) {
                $extender->created($page, $data);
            }

            return $page;
        });
    }

    private function parentPage(): ?Page
    {
        $record = $this->isUnderParent ? $this->getRecord() : null;

        return $record instanceof Page ? $record : null;
    }

    private function maySubPagesBeCreated(): bool
    {
        return $this->getPageResource()::canCreate() && $this->pageTypeOptions() !== [];
    }

    /** @return list<NewPageFormExtender> */
    private function extenders(): array
    {
        $extenders = [];

        foreach (app()->tagged(NewPageFormExtender::TAG) as $extender) {
            if ($extender instanceof NewPageFormExtender) {
                $extenders[] = $extender;
            }
        }

        return $extenders;
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $parent = $this->parentPage();
        $site = $parent instanceof Page
            ? $this->sites()->firstWhere('id', $parent->site_id)
            : ResolvePageCreationSiteAction::run($this->siteIdUsing instanceof Closure ? $this->evaluate($this->siteIdUsing) : null);
        $language = ResolvePageJourneyLanguageAction::run($site?->id, $this->languageIdUsing instanceof Closure ? $this->evaluate($this->languageIdUsing) : null);
        $languages = $this->languageOptions($site);
        // The site's languages come in no fixed order, so without a choice it is the main one, not the first.
        $languageId = collect([$language?->id, $site?->language_id])
            ->first(static fn (?int $id): bool => $id !== null && array_key_exists($id, $languages));
        $defaultType = Page::getDefaultType($this->getPageResource()::getResourceName())?->getKey();
        $types = $this->pageTypeOptions();

        return [
            'site_id' => $site?->id,
            'language_id' => $languageId ?? array_key_first($languages) ?? $site?->language_id,
            'blueprint_id' => array_key_exists((int) $defaultType, $types) ? $defaultType : array_key_first($types),
        ];
    }

    /** @return array<int, Component> */
    private function fields(): array
    {
        $sites = $this->sites();
        $types = $this->pageTypeOptions();

        return [
            TextInput::make('name')
                ->label(__('capell-admin::form.title'))
                ->required()
                // A rule, not maxLength(): the browser would cut a pasted title short without a word.
                ->rules(['max:255'])
                ->autofocus(),
            Select::make('blueprint_id')
                ->label(__('capell-admin::form.page_template'))
                ->options($types)
                ->required()
                ->native(false)
                // With one type there is nothing to choose.
                ->visible(count($types) > 1)
                ->dehydratedWhenHidden(),
            // Asked only on a multi-site or multi-language install.
            Select::make('site_id')
                ->label(__('capell-admin::form.site'))
                ->options($sites->pluck('name', 'id')->all())
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set, mixed $state) use ($sites): void {
                    $set('language_id', $sites->firstWhere('id', $state)?->language_id);
                })
                ->visible($sites->count() > 1 && ! $this->isUnderParent)
                ->dehydratedWhenHidden(),
            Select::make('language_id')
                ->label(__('capell-admin::form.language'))
                ->options(fn (Get $get): array => $this->languageOptions($sites->firstWhere('id', $get('site_id'))))
                ->required()
                ->visible(fn (Get $get): bool => count($this->languageOptions($sites->firstWhere('id', $get('site_id')))) > 1)
                ->dehydratedWhenHidden(),
            ...collect($this->extenders())->flatMap(fn (NewPageFormExtender $extender): array => $extender->fields())->all(),
        ];
    }

    /**
     * The site's languages, or those of them the parent page is in.
     *
     * @return array<int, string>
     */
    private function languageOptions(?Site $site): array
    {
        $parent = $this->parentPage();
        $languages = $site->languages ?? new Collection;

        if ($parent instanceof Page) {
            $languages = $languages->whereIn('id', $parent->translations->pluck('language_id')->all());
        }

        /** @var array<int, string> $options */
        $options = $languages->pluck('name', 'id')->all();

        return $options;
    }

    /** @return Collection<int, Site> */
    private function sites(): Collection
    {
        return $this->sitesCache ??= SiteAccess::current()->query(Site::class)->with('languages')->get();
    }

    /**
     * Fixed system types (maintenance, not found, system) are provisioned, not created by editors.
     *
     * @return array<int, string>
     */
    private function pageTypeOptions(): array
    {
        /** @var array<int, string> $options */
        $options = Blueprint::query()
            ->enabled()
            ->pageType()
            ->adminResource($this->getPageResource()::getResourceName())
            ->hiddenSystemGroup()
            ->with('roleRestrictions')
            ->ordered()
            ->get()
            ->reject(fn (Blueprint $type): bool => $this->isUnderParent && ($type->admin['without_parent_page'] ?? false) === true)
            // A type kept for other roles, on every site the person may use. Only a restricted type is worth loading the sites for.
            ->filter(fn (Blueprint $type): bool => ! $type->isRoleRestricted() || $this->sites()->isEmpty() || $this->sites()->contains(
                fn (Site $site): bool => PageTypeAccess::allows((int) $type->getKey(), (int) $site->getKey()),
            ))
            ->pluck('name', 'id')
            ->all();

        return $options;
    }
}
