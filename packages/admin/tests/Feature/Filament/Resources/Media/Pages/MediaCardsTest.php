<?php

declare(strict_types=1);

use Capell\Admin\Actions\Media\CreateExternalVideoMediaAction;
use Capell\Admin\Actions\ReplaceMediaFileAction;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Media\Pages\ListMedia;
use Capell\Admin\Support\Media\LibraryUploadRule;
use Capell\Core\Models\Media as CapellMedia;
use Capell\Core\Models\Site;
use Capell\Core\Support\Media\ExternalVideoUrl;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once dirname(__DIR__, 8) . '/tests/Support/DomQuery.php';

uses(CreatesAdminUser::class)->group('media');

beforeEach(function (): void {
    test()->actingAsAdmin();
    // Uploads must commit independently of the test harness rollback.
    DB::commit();

    Storage::fake('local');
    Storage::fake('public');
    config()->set('capell.media.model', CapellMedia::class);
    config()->set('media-library.media_model', CapellMedia::class);
});

/** A film file that says how long it plays and has nothing else in it. */
function shortFilm(string $name, int $seconds = 72): UploadedFile
{
    $facts = "\0\0\0\0" . pack('NNNN', 0, 0, 600, $seconds * 600);
    $header = pack('N', 108) . 'mvhd' . str_pad($facts, 100, "\0");

    return UploadedFile::fake()->createWithContent($name, pack('N', 24) . 'ftypisom' . pack('N', 512) . 'isommp42' . pack('N', 116) . 'moov' . $header);
}

it('shows a linked film with our own copy of its picture, a play sign and its length', function (): void {
    Http::fake([
        'vimeo.com/*' => Http::response(['title' => 'How we bake', 'duration' => 72, 'thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg']),
        'i.vimeocdn.com/*' => Http::response(UploadedFile::fake()->image('still.jpg', 640, 360)->getContent()),
    ]);
    $film = CreateExternalVideoMediaAction::run(Site::factory()->createOne(), '', expectPresent(ExternalVideoUrl::parse('https://vimeo.com/76979871')));

    $page = domXPath(Livewire::test(ListMedia::class)->assertSuccessful()->html());

    expect(domNodes($page, '//*[@data-media-card-picture]//img/@src')[0]->nodeValue)->toBe($film->videoPoster()?->url())
        ->and(domCount($page, '//*[@data-media-card-play]'))->toBe(1)
        ->and(domNodes($page, '//*[@data-media-card-length]')[0]->textContent)->toContain('1:12');
});

it('has no link inside another link on a card, which a browser would break apart', function (): void {
    CapellMedia::factory()->model(Site::factory()->createOne())->fileType('png')->createOne(['collection_name' => 'uploads', 'name' => 'Campaign hero']);
    $html = Livewire::test(ListMedia::class)->html();
    preg_match_all('~<a\b|</a>~', $html, $links);
    $open = 0;

    foreach ($links[0] as $link) {
        $open += $link === '</a>' ? -1 : 1;
        expect($open)->toBeLessThanOrEqual(1);
    }

    $page = domXPath($html);
    expect(domCount($page, '//a[contains(@href, "/edit")][contains(., "Campaign hero")]'))->toBe(1);
});

it('knows how long an uploaded film plays, and a picture is no film', function (): void {
    $site = Site::factory()->createOne();
    Livewire::test(ListMedia::class)
        ->callAction('upload-files', ['site_id' => $site->getKey(), 'files' => [shortFilm('shop.mp4')]])
        ->assertHasNoActionErrors();

    expect(CapellMedia::query()->sole()->videoLength())->toBe(72);

    CapellMedia::query()->sole()->forceDelete();
    CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);
    $page = domXPath(Livewire::test(ListMedia::class)->html());

    expect(domCount($page, '//*[@data-media-card-picture]//img'))->toBe(1)
        ->and(domCount($page, '//*[@data-media-card-play] | //*[@data-media-card-length]'))->toBe(0);
});

it('shows the length of the new film once its file is replaced', function (): void {
    $film = Site::factory()->createOne()->addMedia(shortFilm('shop.mp4'))->toMediaCollection('uploads', 'public');
    assert($film instanceof CapellMedia);

    // Held until the end: the file goes away with the object.
    $longer = shortFilm('longer.mp4', 95);
    ReplaceMediaFileAction::run($film, $longer->getPathname());

    expect($film->refresh()->videoLength())->toBe(95);
});

it('forgets the length of the film that was linked before', function (): void {
    Http::fake(['vimeo.com/api/oembed.json?*76979871*' => Http::response(['duration' => 72]), '*' => Http::response('', 404)]);
    $film = CreateExternalVideoMediaAction::run(Site::factory()->createOne(), 'Bread', expectPresent(ExternalVideoUrl::parse('https://vimeo.com/76979871')));
    expect($film->videoLength())->toBe(72);

    Livewire::test(EditMedia::class, ['record' => $film->getKey()])
        ->fillForm(['external_video_url' => 'https://vimeo.com/22439234'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($film->refresh()->videoLength())->toBeNull();
});

it('notes a missing credit without raising the alarm, and still raises it for a missing description', function (string $layout): void {
    config()->set('capell-admin.media_library.default_layout', $layout);
    $site = Site::factory()->createOne();
    $colour = static function (string $label): string {
        $page = domXPath(Livewire::test(ListMedia::class)->html());

        return implode(' ', array_map(
            static fn (DOMElement $badge): string => $badge->getAttribute('class'),
            domElements($page, sprintf('//*[contains(concat(" ", @class, " "), " fi-badge ")][contains(., "%s")]', $label)),
        ));
    };

    CapellMedia::factory()->model($site)->fileType('mp4')->createOne(['collection_name' => 'uploads', 'mime_type' => 'video/mp4']);
    expect($colour(__('capell-admin::media.health_issues.missing_rights')))->toContain('fi-badge')->not->toMatch('/fi-color-(danger|warning)/');

    CapellMedia::factory()->model($site)->fileType('png')->createOne(['collection_name' => 'uploads']);
    expect($colour(__('capell-admin::media.health_issues.missing_alt')))->toMatch('/fi-color-(danger|warning)/');
})->with(['grid', 'list']);

it('asks for files or a link: neither is marked as required, and sending neither is refused', function (): void {
    Site::factory()->createOne();
    $window = Livewire::test(ListMedia::class)->mountAction('upload-files');
    $files = sprintf('//*[contains(@class, "fi-fo-field-label-content")][contains(., "%s")]', __('capell-admin::media.upload_files_field'));
    $page = domXPath($window->getMountedActionModalHtml());

    expect(domCount($page, $files))->toBeGreaterThan(0)
        ->and(domCount($page, $files . '//*[contains(@class, "required-mark")]'))->toBe(0);

    $window->callMountedAction()->assertHasActionErrors(['files']);
    expect(CapellMedia::query()->count())->toBe(0);
});

it('names the settings that keep films out', function (array $settings, string $file, string $request, array $named, array $notNamed): void {
    config()->set($settings);
    $settings = array_keys(LibraryUploadRule::settingsBelowFilms($file, $request));

    foreach ($named as $setting) {
        expect($settings)->toContain($setting);
    }

    foreach ($notNamed as $setting) {
        expect($settings)->not->toContain($setting);
    }

    expect($settings === [])->toBe($named === []);
})->with([
    'a server as it comes' => [
        ['media-library.max_file_size' => 104857600, 'livewire.temporary_file_upload.rules' => ['file', 'max:102400'], 'files.max_upload_mb' => null],
        '2M', '8M', ['upload_max_filesize', 'post_max_size'], ['media-library.max_file_size'],
    ],
    'only the library is small' => [
        ['media-library.max_file_size' => 10485760, 'livewire.temporary_file_upload.rules' => ['file', 'max:102400'], 'files.max_upload_mb' => null],
        '64M', '64M', ['media-library.max_file_size'], ['upload_max_filesize', 'post_max_size'],
    ],
    'room for films' => [
        ['media-library.max_file_size' => 104857600, 'livewire.temporary_file_upload.rules' => ['file', 'max:102400'], 'files.max_upload_mb' => null],
        '50M', '50M', [], ['upload_max_filesize', 'post_max_size'],
    ],
]);

it('tells an editor how large a file can be and what to do with a film, without names of settings', function (): void {
    Site::factory()->createOne();
    config()->set('media-library.max_file_size', 1024 * 1024);

    Livewire::test(ListMedia::class)
        ->mountAction('upload-files')
        ->assertMountedActionModalSee(['1 MB', 'link', 'developer'])
        ->assertMountedActionModalDontSee(['max_file_size', 'upload_max_filesize', 'post_max_size']);
});

it('says that a film can be opened by its address once one is chosen, and not for a picture', function (): void {
    Site::factory()->createOne();
    $notice = __('capell-admin::media.upload_video_address');

    Livewire::test(ListMedia::class)
        ->mountAction('upload-files')
        ->assertMountedActionModalDontSee($notice)
        ->fillForm(['files' => [UploadedFile::fake()->image('shop.jpg')]])
        ->assertMountedActionModalDontSee($notice)
        ->fillForm(['files' => [UploadedFile::fake()->image('shop.jpg'), shortFilm('SHOP.MP4')]])
        ->assertMountedActionModalSee($notice);
});

it('names the button and its window for files and links alike', function (): void {
    Site::factory()->createOne();

    Livewire::test(ListMedia::class)
        ->assertActionHasLabel('upload-files', 'Add media')
        ->mountAction('upload-files')
        ->assertMountedActionModalSee('Add media');
});

it('leaves the size out where a link has none', function (): void {
    $film = CreateExternalVideoMediaAction::run(Site::factory()->createOne(), 'Product tour', expectPresent(ExternalVideoUrl::parse('https://youtu.be/FgalLC99jzY')));

    Livewire::test(ListMedia::class)->assertCanSeeTableRecords([$film])->assertSee('Product tour')->assertDontSee(['—', '0 B']);
});
