<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\ListRecentlyDeletedRecordsAction;
use Capell\Admin\Actions\RestorePageCascadeAction;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Actions\ForceDeleteAction;
use Capell\Admin\Filament\Concerns\HasCapellPageShield;
use Capell\Admin\Filament\Concerns\Validate\PageValidation;
use Capell\Admin\Filament\Contracts\ValidatesDelete;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\Media\RestoredPhotosMessage;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Actions\Enums\ActionStatus;
use Filament\Notifications\Notification;
use Filament\Pages\Page as FilamentPage;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\WithPagination;
use Override;

/**
 * Central "Recently Deleted" view across the soft-deletable resources.
 *
 * The one place to bring back deleted Pages, Media and Layouts. Blueprints
 * and Sites are not listed here; Sites have their own restore on the Sites list.
 */
class RecentlyDeletedPage extends FilamentPage implements ValidatesDelete
{
    use HasCapellPageShield;
    use PageValidation;
    use WithPagination;

    public string $search = '';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTrash;

    protected static ?string $slug = 'recently-deleted';

    protected static ?int $navigationSort = 90;

    // Reached from the sidebar footer link: it covers every group, so it has no group of its own.
    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'capell-admin::filament.pages.recently-deleted';

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-admin::generic.recently_deleted');
    }

    public function updatedSearch(): void
    {
        $this->resetPage(pageName: 'pagePage');
        $this->resetPage(pageName: 'mediaPage');
        $this->resetPage(pageName: 'layoutPage');
    }

    #[Override]
    public function getTitle(): string
    {
        return __('capell-admin::generic.recently_deleted');
    }

    public function restoreRecord(string $resource, int $id): void
    {
        $model = match ($resource) {
            'page' => SiteAccess::current()->query(Page::class)->onlyTrashed()->find($id),
            'media' => SiteAccess::current()->query(Media::class)->onlyTrashed()->find($id),
            'layout' => SiteAccess::current()->query(Layout::class)->onlyTrashed()->find($id),
            default => null,
        };

        if ($model === null) {
            return;
        }

        $result = $model instanceof Page ? RestorePageCascadeAction::make()->restoreWithResult($model) : null;
        $restored = $result !== null
            ? $result->restored
            : $model->getConnection()->transaction(function () use ($model): bool {
                $locked = SiteAccess::current()->query($model::class)->onlyTrashed()->whereKey($model->getKey())->lockForUpdate()->first();
                if ($locked === null) {
                    return false;
                }

                Gate::authorize('restore', $locked);

                return $locked->restore();
            });

        if (! $restored) {
            Notification::make()
                ->title(__('capell-admin::message.recently_deleted_restore_cascade_denied'))
                ->warning()
                ->send();

            return;
        }

        $notification = Notification::make()->title(__('capell-admin::message.recently_deleted_restored'));
        if ($result?->notice !== null) {
            $notification->body($result->notice)->warning();
        } else {
            $notification->success();
        }

        RestoredPhotosMessage::addTo($notification)->send();
    }

    public function forceDeleteRecord(string $resource, int $id): void
    {
        $model = match ($resource) {
            'page' => SiteAccess::current()->query(Page::class)->onlyTrashed()->find($id),
            'media' => SiteAccess::current()->query(Media::class)->onlyTrashed()->find($id),
            'layout' => SiteAccess::current()->query(Layout::class)->onlyTrashed()->find($id),
            default => null,
        };

        if ($model === null) {
            return;
        }

        $action = ForceDeleteAction::make()
            ->record($model)
            ->livewire($this)
            ->successNotification(Notification::make()
                ->title(__('capell-admin::message.recently_deleted_force_deleted'))
                ->warning());

        try {
            $action->callBefore();
            $action->call();
            $action->callAfter();
        } catch (Halt) {
            return;
        }

        if ($action->getStatus() === ActionStatus::Success) {
            $action->sendSuccessNotification();
        } else {
            $action->sendFailureNotification();
        }

    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function getViewData(): array
    {
        return [
            'groups' => $this->collectGroups(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectGroups(): array
    {
        $pages = ListRecentlyDeletedRecordsAction::run('page', $this->search, $this->getPage('pagePage'));
        $media = ListRecentlyDeletedRecordsAction::run('media', $this->search, $this->getPage('mediaPage'));
        $pageResource = AdminSurfaceLookup::resource(ResourceEnum::Page);
        $mediaResource = AdminSurfaceLookup::resource(ResourceEnum::Media);

        $groups = [
            [
                'label' => (string) __('capell-admin::generic.pages'),
                'icon' => 'heroicon-o-document-text',
                'resource' => 'page',
                'items' => new Collection($pages->items()),
                'pagination' => $pages,
                'url' => $pageResource::canViewAny() ? $pageResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]) : null,
            ],
            [
                'label' => (string) __('capell-admin::generic.media'),
                'icon' => 'heroicon-o-photo',
                'resource' => 'media',
                'items' => new Collection($media->items()),
                'pagination' => $media,
                'url' => $mediaResource::canViewAny() ? $mediaResource::getUrl('index', ['filters' => ['trashed' => ['value' => '0']]]) : null,
            ],
        ];

        // Layouts are listed only to people who can see layouts at all.
        if (Gate::allows('viewAny', Layout::class)) {
            $layouts = ListRecentlyDeletedRecordsAction::run('layout', $this->search, $this->getPage('layoutPage'));

            $groups[] = [
                'label' => (string) __('capell-admin::generic.layouts'),
                'icon' => 'heroicon-o-rectangle-group',
                'resource' => 'layout',
                'items' => new Collection($layouts->items()),
                'pagination' => $layouts,
                'url' => null,
            ];
        }

        return $groups;
    }
}
