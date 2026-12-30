<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Core\Data\Media\StandardVideoData;
use Capell\Core\Models\Language;
use Capell\Core\Models\Media;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

uses(CreatesAdminUser::class)
    ->group('site');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

function libraryVideoOf(Site $site, string $name, string $link = 'https://films.example.test/day.mp4'): Media
{
    $media = Media::factory()->makeOne(['model_type' => $site->getMorphClass(), 'model_id' => $site->getKey(), 'name' => $name]);
    $media->setExternalVideo(expectPresent(ExternalVideoUrl::parse($link)))->save();

    return $media;
}

it('keeps the standard video of the site and of a language', function (): void {
    $undoRepeaterFake = Repeater::fake();
    $site = Site::factory()->createOne();
    $german = Language::factory()->german()->createOne();
    $everywhere = libraryVideoOf($site, 'A morning in the shop');
    $forGerman = libraryVideoOf($site, 'Willkommen');

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->fillForm([
            'meta.standard_video.media_id' => $everywhere->id,
            'meta.standard_video.languages' => [['language_id' => $german->id, 'media_id' => $forGerman->id]],
        ])
        ->call('save')
        ->assertHasNoFormErrors();
    $undoRepeaterFake();

    $chosen = StandardVideoData::fromSite($site->refresh());
    expect($chosen->mediaId)->toBe($everywhere->id)
        ->and($chosen->languages)->toBe([$german->id => $forGerman->id]);
});

it('offers and accepts only videos of this site that play for everybody', function (): void {
    $site = Site::factory()->createOne();
    $fine = libraryVideoOf($site, 'A morning in the shop');
    $refused = [
        'on YouTube' => libraryVideoOf($site, 'On YouTube', 'https://youtu.be/FgalLC99jzY'),
        'of another site' => libraryVideoOf(Site::factory()->createOne(), 'Of another site'),
    ];

    foreach ($refused as $video) {
        Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
            ->assertFormFieldExists('meta.standard_video.media_id', static fn ($field): bool => array_keys($field->getOptions()) === [$fine->id])
            ->fillForm(['meta.standard_video.media_id' => $video->id])
            ->call('save')
            ->assertHasFormErrors(['meta.standard_video.media_id']);
    }

    expect(StandardVideoData::fromSite($site->refresh())->mediaIds())->toBe([]);
});

it('says when the chosen video is gone and still lets the site be saved', function (): void {
    $site = Site::factory()->createOne();
    $video = libraryVideoOf($site, 'A morning in the shop');
    $site->update(['meta' => [...($site->meta ?? []), StandardVideoData::META_KEY => ['media_id' => $video->id, 'languages' => []]]]);
    $gone = (string) __('capell-admin::media.standard_video_gone');

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])->assertDontSee($gone);

    $video->delete();

    Livewire::test(EditSite::class, ['record' => $site->getRouteKey()])
        ->assertSee($gone)
        ->call('save')
        ->assertHasNoFormErrors();

    expect(StandardVideoData::fromSite($site->refresh())->mediaIds())->toBe([]);
});
