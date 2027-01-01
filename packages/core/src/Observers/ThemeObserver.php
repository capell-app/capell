<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Actions\ClearGeneratedThemeImageAction;
use Capell\Core\Actions\GenerateThemeImageAction;
use Capell\Core\Actions\GenerateUniqueKeyAction;
use Capell\Core\Actions\InvalidateGeneratedThemeImageAction;
use Capell\Core\Actions\UpdateTailwindClassesFileAction;
use Capell\Core\Actions\ValidateStoredViewSelectorsAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\ThemeColorsUpdated;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\CapellCoreHelper;
use Illuminate\Support\Facades\DB;

class ThemeObserver
{
    public function creating(Theme $theme): void
    {
        if ($theme->key === 'default' && ! array_key_exists('default', $theme->getAttributes())) {
            $theme->default = ! Theme::query()->default()->exists();
        }
    }

    public function saving(Theme $theme): void
    {
        ValidateStoredViewSelectorsAction::run($theme);

        $key = $theme->getAttribute('key');

        if (! is_string($key) || $key === '') {
            $theme->key = GenerateUniqueKeyAction::run($theme);
            $key = $theme->key;
        }

        $theme->active_key = $theme->deleted_at === null ? $key : null;
    }

    public function saved(Theme $theme): void
    {
        // What a theme does not say itself comes from its type, and a selection of themes comes here without it.
        $theme->loadMissing('blueprint');

        CapellCoreHelper::flushCache([
            CacheEnum::HasFoundationTheme,
            CacheEnum::Site,
            CacheEnum::RelationExists,
        ]);
        $this->purgeFrontendCdnCache($theme);

        $mainClass = $theme->getMeta('main_class');
        if (is_string($mainClass) && $mainClass !== '') {
            UpdateTailwindClassesFileAction::run([$mainClass]);
        }

        $this->queueGeneratedImage($theme);
    }

    public function created(Theme $theme): void
    {
        if ($theme->colors !== []) {
            event(new ThemeColorsUpdated($theme));
        }
    }

    public function updated(Theme $theme): void
    {
        if ($theme->colorsHaveChanged()) {
            event(new ThemeColorsUpdated($theme));
        }
    }

    public function deleted(Theme $theme): void
    {
        if ($theme->active_key !== null) {
            $theme->forceFill(['active_key' => null])->saveQuietly();
        }

        $this->saved($theme);
    }

    public function restored(Theme $theme): void
    {
        $theme->forceFill(['active_key' => $theme->key])->saveQuietly();

        $this->saved($theme);
    }

    private function queueGeneratedImage(Theme $theme): void
    {
        if ($theme->hasManualAdminImage()) {
            ClearGeneratedThemeImageAction::run($theme);

            return;
        }

        $admin = is_array($theme->admin) ? $theme->admin : [];
        $signature = $theme->generatedImageSignature();

        if (($admin['generated_image_signature'] ?? null) === $signature
            && in_array($admin['generated_image_status'] ?? null, ['pending', 'ready'], true)) {
            return;
        }

        InvalidateGeneratedThemeImageAction::run($theme, $signature);
        // A worker must not look for a theme that is not saved yet.
        DB::afterCommit(static fn () => GenerateThemeImageAction::dispatch((int) $theme->getKey(), $signature));
    }

    /** A page shows the theme of its layout before the theme of its site, so both kinds of site are refreshed. */
    private function purgeFrontendCdnCache(Theme $theme): void
    {
        $layoutSiteIds = $theme->layouts()->distinct()->pluck('site_id');

        // The default theme, and a layout without a site, can be shown by every site.
        $siteIds = $theme->default || $layoutSiteIds->contains(null)
            ? Site::query()->pluck('id')
            : $theme->sites()->pluck('id')->merge($layoutSiteIds)->unique();

        event(new FrontendSurrogateKeysInvalidated(array_values($siteIds
            ->map(fn (int $siteId): string => 'site-' . $siteId)
            ->all())));
    }
}
