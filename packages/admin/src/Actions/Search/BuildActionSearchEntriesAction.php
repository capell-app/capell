<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Search;

use Capell\Admin\Actions\Users\InviteUserAction;
use Capell\Admin\Data\Search\AdminSearchEntryData;
use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Admin\Support\PaletteAccess;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Lists the actions the person can take, for the admin search box: making a page, uploading
 * files and inviting someone, then every command palette entry with a destination. Packages
 * add theirs with CapellAdmin::registerCommand(), which already decides who sees each one.
 * Each core action opens its modal on the list screen through Filament's `?action=` address.
 */
final class BuildActionSearchEntriesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  list<string>  $screenUrls  screens the search already lists, so Core's "Go to" commands for them are left out
     * @return list<AdminSearchEntryData>
     */
    public function handle(array $screenUrls = []): array
    {
        $actor = Filament::auth()->user();

        if (Filament::getCurrentPanel() === null || $actor === null) {
            return [];
        }

        $entries = [];

        $pages = $this->resource(ResourceEnum::Page);
        if ($pages !== null && $pages::canCreate() && SiteAccess::current()->allowedSiteIds() !== []) {
            $entries[] = new AdminSearchEntryData(
                label: (string) __('capell-admin::button.new_page'),
                url: $pages::getUrl('index', ['action' => 'create']),
            );
        }

        $media = $this->resource(ResourceEnum::Media);
        // Upload needs a site to put the files in, as on the media list.
        if ($media !== null && $media::canCreate() && SiteAccess::current()->query(Site::class)->exists()) {
            $entries[] = new AdminSearchEntryData(
                label: (string) __('capell-admin::media.upload_files'),
                url: $media::getUrl('index', ['action' => 'upload-files']),
                keywords: [(string) __('capell-admin::palette.search_media_keyword')],
            );
        }

        $users = $this->resource(ResourceEnum::User);
        if ($users !== null && $actor instanceof Authenticatable && InviteUserAction::hasGrantablePreset($actor)) {
            $entries[] = new AdminSearchEntryData(
                label: (string) __('capell-admin::invitations.action.label'),
                url: $users::getUrl('index', ['action' => 'inviteUser']),
                keywords: [(string) __('capell-admin::palette.search_users_keyword')],
            );
        }

        $palette = resolve(PaletteAccess::class);
        foreach ($palette->forRender()->commands as $command) {
            if ($command->url === null) {
                continue;
            }

            if ($palette->isCoreCommand($command->id) && in_array($command->url, $screenUrls, true)) {
                continue;
            }

            $entries[] = new AdminSearchEntryData(
                label: $command->label,
                url: $command->url,
                description: $command->description,
            );
        }

        return $entries;
    }

    /** @return class-string<resource>|null the resource, when this panel serves it and the person can open it */
    private function resource(ResourceEnum $type): ?string
    {
        $resource = AdminSurfaceLookup::resourceIfRegistered($type);

        if ($resource === null || ! in_array($resource, Filament::getCurrentPanel()?->getResources() ?? [], true)) {
            return null;
        }

        return $resource::canAccess() ? $resource : null;
    }
}
