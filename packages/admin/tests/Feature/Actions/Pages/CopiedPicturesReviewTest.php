<?php

declare(strict_types=1);

use Capell\Admin\Actions\ReplicateLayoutAction;
use Capell\Admin\Actions\ReplicatePageAction;
use Capell\Admin\Actions\Users\ApplyRoleTemplateAction;
use Capell\Admin\Enums\RolePreset;
use Capell\Core\Contracts\Permissions\RoleTemplatePermissions;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Models\Translation;
use Capell\Core\Support\Publishing\MediaReviewGuard;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('media');
    $this->language = Language::factory()->english()->createOne(['default' => true]);
    $this->site = Site::factory()->language($this->language)->withTranslations($this->language)->createOne();
    $this->layout = Layout::factory()->createOne(['site_id' => $this->site->id]);
    $this->theme = Theme::factory()->createOne();
    $this->page = Page::factory()->createOne(['site_id' => $this->site->id, 'layout_id' => $this->layout->id]);
    addDescribedPicture($this->layout);
    addDescribedPicture($this->theme);

    config(['permission.teams' => true]);
    resolve(PermissionRegistrar::class)->teams = true;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (resolve(RoleTemplatePermissions::class)->permissionsFor(RolePreset::Author->template()) as $name) {
        Permission::findOrCreate($name, 'web');
    }

    test()->actingAsAdmin();
    /** @var User $admin */
    $admin = auth()->user();
    $author = User::factory()->createOne();
    ApplyRoleTemplateAction::run($admin, $author, RolePreset::Author, $this->site);
    $author = User::query()->findOrFail($author->id);
    $author->assignedSiteIds = collect([$this->site->id]);

    test()->actingAs($author);
});

afterEach(function (): void {
    auth()->logout();
    resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
    resolve(PermissionRegistrar::class)->teams = false;
    resolve(PermissionRegistrar::class)->forgetCachedPermissions();
    config(['permission.teams' => false]);
});

function addDescribedPicture(Model&HasMedia $record): Media
{
    $added = $record->addMedia(UploadedFile::fake()->image('hall.jpg', 60, 40))->toMediaCollection('image', 'public');
    $picture = Media::query()->whereKey($added->getKey())->firstOrFail();
    $picture->translations()->create(['language_id' => test()->language->id, 'title' => 'The hall']);

    return $picture;
}

/** @return list<string> */
function pictureWords(Model&HasMedia $record): array
{
    return array_values(Translation::query()
        ->where('translatable_type', (new Media)->getMorphClass())
        ->whereIn('translatable_id', Media::query()->where(['model_type' => $record->getMorphClass(), 'model_id' => $record->getKey()])->pluck('id'))
        ->get()
        ->map(static fn (Translation $words): string => (string) $words->title)
        ->all());
}

it('lets an author copy a page together with the described pictures of what it is shown with', function (): void {
    $copy = ReplicatePageAction::run($this->page);
    $layout = ReplicateLayoutAction::run($this->layout);
    $theme = $this->theme->replicate()->forceFill(['key' => 'copied-theme', 'name' => 'Copied theme', 'default' => false]);
    $theme->save();

    foreach ([$layout, $theme] as $record) {
        MediaReviewGuard::forNewRecord($record, static fn (): Media => addDescribedPicture($record));
    }

    $copy->update(['layout_id' => $layout->id]);

    expect(pictureWords($layout))->toBe(['The hall'])
        ->and(pictureWords($theme))->toBe(['The hall'])
        ->and(pictureWords($this->layout))->toBe(['The hall'])
        ->and(pictureWords($this->theme))->toBe(['The hall']);
});

it('still refuses a picture, its words and a moved picture on a record that existed before, in the same step', function (): void {
    $new = ReplicateLayoutAction::run($this->layout);
    $old = Media::query()->where(['model_type' => $this->layout->getMorphClass(), 'model_id' => $this->layout->id])->firstOrFail();
    $german = Language::factory()->createOne(['code' => 'de', 'default' => false]);

    MediaReviewGuard::forNewRecord($new, function () use ($new, $old, $german): void {
        expect(fn (): Media => addDescribedPicture($this->layout))->toThrow(AuthorizationException::class)
            ->and(fn (): Model => $old->translations()->create(['language_id' => $german->id, 'title' => 'Der Saal']))->toThrow(AuthorizationException::class)
            ->and(fn (): bool => $old->forceFill(['model_id' => $new->id])->save())->toThrow(AuthorizationException::class);

        // A step inside the step ends without ending this one.
        MediaReviewGuard::forNewRecord($new, static fn (): null => null);
        addDescribedPicture($new);
    });

    expect(pictureWords($this->layout))->toBe(['The hall'])->and(pictureWords($new))->toBe(['The hall']);
});

it('does not take a record that existed before for a new one', function (): void {
    $stored = Layout::query()->whereKey($this->layout->id)->firstOrFail();

    expect(fn (): mixed => MediaReviewGuard::forNewRecord($stored, static fn (): Media => addDescribedPicture($stored)))->toThrow(AuthorizationException::class)
        ->and(pictureWords($stored))->toBe(['The hall']);
});

it('holds pictures back again once the step is over, also when it failed', function (bool $fails): void {
    $new = ReplicateLayoutAction::run($this->layout);

    try {
        MediaReviewGuard::forNewRecord($new, static function () use ($fails): void {
            throw_if($fails, RuntimeException::class, 'The step failed.');
        });
    } catch (RuntimeException) {
    }

    expect(fn (): Media => addDescribedPicture($new))->toThrow(AuthorizationException::class)
        ->and(pictureWords($new))->toBe([]);
})->with(['it worked' => false, 'it failed' => true]);
