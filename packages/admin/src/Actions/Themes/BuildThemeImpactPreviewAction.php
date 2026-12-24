<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Themes;

use Capell\Admin\Actions\Layouts\BuildLayoutImpactPreviewAction;
use Capell\Core\Data\EditorImpact\EditorImpactPreviewData;
use Capell\Core\Models\Theme;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class BuildThemeImpactPreviewAction
{
    use AsFake;
    use AsObject;

    private const int CACHE_SECONDS = 60;

    /** Pages on a site that uses the theme, or that use a layout of the theme. */
    public function handle(Theme $theme): ?EditorImpactPreviewData
    {
        $actor = auth()->user();

        if (! $actor instanceof Authenticatable || ! Gate::forUser($actor)->allows('update', $theme)) {
            return null;
        }

        // The theme form re-renders on every live field change; build the list once and reuse it briefly.
        // Stored as an array: a new Laravel site does not read objects back from its cache.
        return EditorImpactPreviewData::from(Cache::remember(
            sprintf('capell-admin:theme-impact-plan:%s:%s:%s', $theme->getKey(), $actor->getAuthIdentifier(), $theme->updated_at?->timestamp),
            self::CACHE_SECONDS,
            fn (): array => $this->build($theme)->toArray(),
        ));
    }

    private function build(Theme $theme): EditorImpactPreviewData
    {
        return BuildLayoutImpactPreviewAction::make()->previewFor(
            $theme,
            fn (Builder $query): Builder => $query->where(
                fn (Builder $inner): Builder => $inner
                    // A page whose layout names another theme renders with that theme, so only unthemed layouts fall back to the site's.
                    ->where(fn (Builder $viaSite): Builder => $viaSite
                        ->whereHas('site', fn (Builder $site): Builder => $site->where('theme_id', $theme->getKey()))
                        ->where(fn (Builder $layoutless): Builder => $layoutless
                            ->whereDoesntHave('layout')
                            ->orWhereHas('layout', fn (Builder $layout): Builder => $layout
                                ->whereNull('theme_id')
                                ->orWhere('theme_id', $theme->getKey()))))
                    ->orWhereHas('layout', fn (Builder $layout): Builder => $layout->where('theme_id', $theme->getKey())),
            ),
        );
    }
}
