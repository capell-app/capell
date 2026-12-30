<?php

declare(strict_types=1);

use Capell\Core\Actions\Media\ResolveStandardVideoAction;
use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Core\Support\Media\MediaUse;

function videoOfSite(Site $site, string $link = 'https://films.example.test/day.mp4'): Media
{
    $media = Media::factory()->makeOne(['model_type' => $site->getMorphClass(), 'model_id' => $site->getKey()]);
    $media->setExternalVideo(expectPresent(ExternalVideoUrl::parse($link)))->save();

    return $media;
}

/** @param array<int, int> $languages */
function chooseStandardVideo(Site $site, ?int $mediaId, array $languages = []): void
{
    $rows = [];

    foreach ($languages as $languageId => $id) {
        $rows[] = ['language_id' => $languageId, 'media_id' => $id];
    }

    $site->update(['meta' => [...($site->meta ?? []), StandardVideoData::META_KEY => ['media_id' => $mediaId, 'languages' => $rows]]]);
}

it('shows the video of the language first and then the one of the site', function (): void {
    $site = Site::factory()->createOne();
    $german = Language::factory()->german()->createOne();
    $french = Language::factory()->french()->createOne();
    $all = videoOfSite($site);
    $forGerman = videoOfSite($site, 'https://films.example.test/willkommen.mp4');
    chooseStandardVideo($site, $all->id, [$german->id => $forGerman->id]);

    expect(ResolveStandardVideoAction::run($site, $german)?->id)->toBe($forGerman->id)
        ->and(ResolveStandardVideoAction::run($site, $french)?->id)->toBe($all->id)
        ->and(ResolveStandardVideoAction::run($site)?->id)->toBe($all->id);

    // The German one is gone: the site's own takes its place, and with that gone there is none.
    $forGerman->delete();
    expect(ResolveStandardVideoAction::run($site, $german)?->id)->toBe($all->id);
    $all->delete();
    expect(ResolveStandardVideoAction::run($site, $german))->toBeNull();
});

it('never uses a video that asks a visitor first, or one of another site', function (): void {
    $site = Site::factory()->createOne();

    chooseStandardVideo($site, videoOfSite($site, 'https://youtu.be/FgalLC99jzY')->id);
    expect(ResolveStandardVideoAction::run($site))->toBeNull();

    chooseStandardVideo($site, videoOfSite($site, 'https://vimeo.com/76979871')->id);
    expect(ResolveStandardVideoAction::run($site))->toBeNull();

    chooseStandardVideo($site, videoOfSite(Site::factory()->createOne())->id);
    expect(ResolveStandardVideoAction::run($site))->toBeNull();
});

it('counts a standard video as in use until another is chosen', function (): void {
    $site = Site::factory()->createOne();
    $first = videoOfSite($site);
    $second = videoOfSite($site);
    expect(MediaUse::isUsed($first))->toBeFalse();

    chooseStandardVideo($site, $first->id);
    expect(MediaUse::isUsed($first))->toBeTrue();

    chooseStandardVideo($site, $second->id);
    expect(MediaUse::isUsed($first))->toBeFalse()->and(MediaUse::isUsed($second))->toBeTrue();
});
