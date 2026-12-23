<?php

declare(strict_types=1);

use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\PagePropertyValue;
use Capell\Core\Models\PropertyDefinition;
use Capell\Core\Models\Translation;

it('force-deletes media soft-deleted past the retention window', function (): void {
    $page = Page::factory()->create();
    $stale = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(40)]);
    $recent = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(5)]);
    $live = Media::factory()->model($page)->create();

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($stale->id)->exists())->toBeFalse()
        ->and(Media::withTrashed()->whereKey($recent->id)->exists())->toBeTrue()
        ->and(Media::query()->whereKey($live->id)->exists())->toBeTrue();
});

it('honours a custom --days window', function (): void {
    $sevenDaysOld = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(7)]);

    artisanCommand('capell:purge-soft-deleted-media', ['--days' => 3])->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($sevenDaysOld->id)->exists())->toBeFalse();
});

it('deletes nothing under --pretend', function (): void {
    $stale = Media::factory()->model(Page::factory()->create())->create(['deleted_at' => now()->subDays(40)]);

    artisanCommand('capell:purge-soft-deleted-media', ['--pretend' => true])
        ->expectsOutputToContain('Would purge')
        ->assertExitCode(0);

    expect(Media::withTrashed()->whereKey($stale->id)->exists())->toBeTrue();
});

it('keeps a file that a page property, the bin or stored text still needs', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $inBin = Page::factory()->create();
    $attributes = ['deleted_at' => now()->subDays(40), 'file_name' => 'harbour.jpg'];
    $inProperty = Media::factory()->model($page)->create($attributes);
    $ofPageInBin = Media::factory()->model($inBin)->create($attributes);
    $linked = Media::factory()->model($page)->create($attributes);
    $unused = Media::factory()->model($page)->create($attributes);
    PagePropertyValue::factory()->create([
        'site_id' => $page->site_id, 'page_id' => $page->id, 'property_definition_id' => PropertyDefinition::factory()->create()->id,
        'translation_id' => null, 'value_text' => null, 'media_id' => $inProperty->id,
    ]);
    $page->translations()->update(['content' => '<img src="' . $linked->getUrl() . '">']);
    $this->travel(-41)->days();
    $inBin->delete();
    $this->travelBack();

    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::withTrashed()->whereKey([$inProperty->id, $ofPageInBin->id, $linked->id, $unused->id])->pluck('id')->all())
        ->toBe([$inProperty->id, $ofPageInBin->id, $linked->id]);
});

it('brings back the photos of a page or layout that comes back, but not one removed before', function (): void {
    $page = Page::factory()->withTranslations()->create();
    $layout = Layout::factory()->create();
    $removed = Media::factory()->model($page)->create(['deleted_at' => now()->subDays(50)]);
    $photos = collect([$page, $page->translations()->firstOrFail(), $layout])
        ->map(fn (Page|Translation|Layout $owner): Media => Media::factory()->model($owner)->create());

    $this->travel(-45)->days();
    $page->delete();
    $layout->delete();
    $this->travel(5)->days();
    $photos->each(fn (Media $photo): ?bool => $photo->delete());
    $this->travelBack();

    $page->refresh()->restore();
    $layout->refresh()->restore();
    artisanCommand('capell:purge-soft-deleted-media')->assertExitCode(0);

    expect(Media::query()->whereKey($photos->pluck('id'))->count())->toBe(3)
        ->and(Media::withTrashed()->whereKey($removed->id)->exists())->toBeFalse();
});
