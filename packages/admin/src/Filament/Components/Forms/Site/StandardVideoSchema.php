<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Site;

use Capell\Core\Actions\Media\ResolveStandardVideoAction;
use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Permissions\SiteAccess;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * The video a site shows where another is missing or cannot be played: one for the whole site, and
 * another for each language that needs it. Only videos of this site's own library can be chosen.
 */
final class StandardVideoSchema
{
    /** For a form that keeps the site's details under `meta`. */
    public static function make(): Section
    {
        return Section::make(__('capell-admin::media.standard_video'))
            ->description(__('capell-admin::media.standard_video_help'))
            ->columnSpanFull()
            ->statePath(StandardVideoData::META_KEY)
            ->visible(static fn (?Model $record): bool => $record instanceof Site && $record->exists)
            ->schema([
                Callout::make(__('capell-admin::media.standard_video_gone'))
                    ->description(__('capell-admin::media.standard_video_gone_help'))
                    ->warning()
                    ->visible(static fn (?Model $record): bool => $record instanceof Site && self::hasLostOne($record)),
                self::videoSelect()
                    ->label(__('capell-admin::media.standard_video_choose'))
                    ->placeholder(__('capell-admin::media.standard_video_none'))
                    ->helperText(__('capell-admin::media.standard_video_kinds')),
                Repeater::make('languages')
                    ->label(__('capell-admin::media.standard_video_languages'))
                    ->addActionLabel(__('capell-admin::media.standard_video_add_language'))
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->columns(2)
                    ->schema([
                        Select::make('language_id')
                            ->label(__('capell-admin::media.standard_video_language'))
                            ->options(static fn (): array => Language::query()->ordered()->pluck('name', 'id')->all())
                            ->distinct()
                            ->required(),
                        self::videoSelect()
                            ->label(__('capell-admin::media.standard_video_choose'))
                            ->placeholder(__('capell-admin::media.standard_video_none')),
                    ]),
            ]);
    }

    private static function videoSelect(): Select
    {
        return Select::make('media_id')
            ->options(static fn (Component $component): array => self::videos(self::siteOf($component))
                ->mapWithKeys(static fn (Media $video): array => [(int) $video->getKey() => $video->name])
                ->all())
            ->searchable()
            // A video that is gone counts as none, and must not keep the site from being saved.
            ->afterStateHydrated(static function (Select $component, mixed $state): void {
                if (filled($state) && self::videos(self::siteOf($component))->doesntContain('id', (int) $state)) {
                    $component->state(null);
                }
            });
    }

    private static function siteOf(Component $component): ?Site
    {
        $record = $component->getRecord();

        return $record instanceof Site ? $record : null;
    }

    /** @return Collection<int, Media> the videos of the site's library that play without asking a visitor first */
    private static function videos(?Site $site): Collection
    {
        if (! $site instanceof Site) {
            return new Collection;
        }

        return once(static fn (): Collection => SiteAccess::current()->query(Media::class)
            ->where('model_type', $site->getMorphClass())
            ->where('model_id', $site->getKey())
            ->where('mime_type', 'like', 'video/%')
            ->orderBy('name')
            ->get()
            ->filter(ResolveStandardVideoAction::canStandIn(...))
            ->values());
    }

    private static function hasLostOne(Site $site): bool
    {
        $chosen = StandardVideoData::fromSite($site)->mediaIds();

        return array_diff($chosen, self::videos($site)->pluck('id')->all()) !== [];
    }
}
