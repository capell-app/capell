<?php

declare(strict_types=1);

namespace Workbench\App\Support;

use Capell\Admin\Filament\Resources\Layouts\LayoutResource;
use Capell\Admin\Filament\Resources\Media\MediaResource;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Data\Media\ExternalVideoData;
use Capell\Core\Models\AssetAttachment;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class RecordStateScreenshotFixture
{
    private const string DisabledLayoutKey = 'record-state-disabled-unused';

    private const string PageLayoutKey = 'record-state-page-layout';

    private const string PageName = 'Scheduled page without an active URL';

    private const string PageSlug = 'scheduled-no-active-url';

    private const string MediaUuid = 'c6de44d7-a8d4-4c5d-9e24-7c6492811d48';

    private const string VideoUuid = '0b6f7f0e-1f5e-4a86-9a2b-6f1f3f0a7c11';

    private const string SiteName = 'Documentation site';

    /**
     * Seeds deterministic local records before the runner starts concurrent
     * captures. The runner visits the normal authenticated resource routes.
     */
    public static function initialize(): void
    {
        DB::transaction(static function (): void {
            $site = Site::query()->first();
            $blueprint = Blueprint::query()->pageType()->first();

            throw_if(! ($site instanceof Site) || ! ($blueprint instanceof Blueprint), ModelNotFoundException::class, 'The screenshot app must be seeded before building the record-state fixture.');

            $pageLayout = self::pageLayout($site);
            self::disabledLayoutFor($site);

            $page = Page::query()->firstOrNew(['name' => self::PageName]);

            if (! $page->exists) {
                $page->uuid = Str::uuid()->toString();
            }

            $page->fill([
                'site_id' => $site->getKey(),
                'layout_id' => $pageLayout->getKey(),
                'blueprint_id' => $blueprint->getKey(),
                'visible_from' => now()->addWeek(),
                'visible_until' => null,
            ])->save();

            $page->translations()->updateOrCreate(
                ['language_id' => $site->language_id],
                [
                    'title' => self::PageName,
                    'content' => '<p>This scheduled page demonstrates a page with no active public URL.</p>',
                    'meta' => ['slug' => self::PageSlug],
                ],
            );

            PageUrl::query()->updateOrCreate(
                [
                    'pageable_type' => $page->getMorphClass(),
                    'pageable_id' => $page->getKey(),
                    'language_id' => $site->language_id,
                    'url' => '/' . self::PageSlug,
                ],
                [
                    'site_id' => $site->getKey(),
                    'status' => false,
                    'type' => null,
                ],
            );

            self::ensureUnusedMedia($page);

            // The public fixture's transport domain is required for routing,
            // but must not appear in a documented site-domain relation table.
            $displaySite = Site::query()->where('name', self::SiteName)->first();

            if (! ($displaySite instanceof Site)) {
                $displaySite = $site->replicate(['uuid']);
                $displaySite->name = self::SiteName;
                $displaySite->default = false;
                $displaySite->save();
            }

            $displaySite->siteDomains()->updateOrCreate([
                'language_id' => $site->language_id,
                'domain' => 'documentation.example',
                'scheme' => 'https',
                'port' => null,
                'path' => null,
            ], [
                'default' => true,
                'status' => true,
            ]);
        });
    }

    public static function site(): Site
    {
        return Site::query()->where('name', self::SiteName)->firstOrFail();
    }

    public static function siteEditUrl(): string
    {
        return SiteResource::getUrl('edit', ['record' => self::site()]);
    }

    public static function pagesUrl(): string
    {
        return PageResource::getUrl('index');
    }

    public static function layoutsUrl(): string
    {
        return LayoutResource::getUrl('index');
    }

    public static function pageEditUrl(): string
    {
        return PageResource::getUrl('edit', ['record' => self::page()]);
    }

    public static function mediaListUrl(): string
    {
        return MediaResource::getUrl('index');
    }

    public static function mediaEditUrl(): string
    {
        $media = self::media();

        throw_unless($media instanceof Media, ModelNotFoundException::class, 'The record-state screenshot fixture has not been initialized.');

        return MediaResource::getUrl('edit', ['record' => $media]);
    }

    /** Made when it is asked for, so the media list of the other captures stays as it is. */
    public static function videoEditUrl(): string
    {
        $video = Media::query()->firstOrNew(['uuid' => self::VideoUuid]);
        $video->fill([
            'name' => 'How we bake a sourdough',
            'model_type' => (new Site)->getMorphClass(),
            'model_id' => self::site()->getKey(),
            'disk' => 'public',
            'file_name' => 'sourdough.mp4',
            'size' => 0,
            'manipulations' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
        ]);
        $link = ExternalVideoUrl::parse('https://films.capell.example/sourdough.mp4');

        throw_unless($link instanceof ExternalVideoData, ModelNotFoundException::class, 'The screenshot video link was not accepted.');

        $video->setExternalVideo($link)->save();

        return MediaResource::getUrl('edit', ['record' => $video]);
    }

    public static function page(): Page
    {
        $page = Page::query()->where('name', self::PageName)->first();

        throw_unless($page instanceof Page, ModelNotFoundException::class, 'The record-state screenshot fixture has not been initialized.');

        return $page;
    }

    public static function disabledLayout(): Layout
    {
        $layout = Layout::query()->where('key', self::DisabledLayoutKey)->first();

        throw_unless($layout instanceof Layout, ModelNotFoundException::class, 'The record-state screenshot fixture has not been initialized.');

        return $layout;
    }

    public static function media(): ?Media
    {
        return Media::query()->where('uuid', self::MediaUuid)->first();
    }

    private static function pageLayout(Site $site): Layout
    {
        return Layout::query()->updateOrCreate(
            [
                'site_id' => $site->getKey(),
                'key' => self::PageLayoutKey,
            ],
            [
                'name' => 'Record state page layout',
                'containers' => [],
                'default' => false,
                'status' => true,
            ],
        );
    }

    private static function disabledLayoutFor(Site $site): Layout
    {
        return Layout::query()->updateOrCreate(
            [
                'site_id' => $site->getKey(),
                'key' => self::DisabledLayoutKey,
            ],
            [
                'name' => 'Disabled unused layout',
                'containers' => [],
                'default' => false,
                'status' => false,
            ],
        );
    }

    private static function ensureUnusedMedia(Page $page): void
    {
        $media = Media::query()->firstOrNew(['uuid' => self::MediaUuid]);

        $sourcePath = dirname(__DIR__, 3) . '/packages/core/resources/screenshot-fixtures/record-state-image.svg';
        throw_if(! is_file($sourcePath), ModelNotFoundException::class, 'The screenshot seed image is missing.');

        $contents = file_get_contents($sourcePath);
        throw_if($contents === false, ModelNotFoundException::class, 'The screenshot seed image could not be read.');

        $media->fill([
            // Kept in the site's library: a photo that belongs to a page counts as used there.
            'collection_name' => 'uploads',
            'name' => 'Unused editorial image',
            'file_name' => 'record-state-image.svg',
            'mime_type' => 'image/svg+xml',
            'disk' => 'public',
            'conversions_disk' => 'public',
            'size' => strlen($contents),
            'manipulations' => [],
            'custom_properties' => [],
            'generated_conversions' => [],
            'responsive_images' => [],
            'order_column' => 0,
            'model_type' => (new Site)->getMorphClass(),
            'model_id' => $page->site_id,
        ])->save();

        $media->translations()->updateOrCreate(
            ['language_id' => $page->site->language_id],
            [
                'title' => 'Unused editorial image',
                'meta' => [
                    'alt' => 'A white circle with a navy plus sign above blue waves',
                    'caption' => 'An editorial image ready to attach to a page',
                    'credit' => 'Capell',
                    'decorative' => false,
                ],
            ],
        );

        Storage::disk($media->disk)->put($media->getKey() . '/' . $media->file_name, $contents);

        AssetAttachment::query()
            ->where('asset_type', $media->getMorphClass())
            ->where('asset_id', (string) $media->getKey())
            ->delete();
    }
}
