<?php

declare(strict_types=1);

use Capell\Admin\Enums\ResourceEnum;
use Capell\Admin\Filament\Pages\SettingsPage;
use Capell\Admin\Filament\Resources\Layouts\Pages\EditLayout;
use Capell\Admin\Filament\Resources\Media\Pages\EditMedia;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Roles\Pages\EditRole;
use Capell\Admin\Filament\Resources\Sites\Pages\EditSite;
use Capell\Admin\Filament\Resources\Sites\Pages\ListSites;
use Capell\Admin\Filament\Resources\Users\Pages\EditUser;
use Capell\Admin\Support\AdminSurfaceLookup;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Models\Theme;
use Capell\Core\Settings\CoreSettings;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('View:SettingsPage');
    $this->anna = test()->createUserWithRole('super_admin', ['name' => 'Anna Colleague']);
    $this->me = test()->createUserWithRole('super_admin', ['name' => 'Me']);
    $this->anna->givePermissionTo('View:SettingsPage');
    $this->me->givePermissionTo('View:SettingsPage');
    test()->actingAs($this->me);
});

function asPerson(User $person, Closure $work): mixed
{
    $before = auth()->user();
    throw_unless($before instanceof User, LogicException::class);
    test()->actingAs($person);

    try {
        return $work();
    } finally {
        test()->actingAs($before);
    }
}

/** @return list<array<string, mixed>> The messages the person got since this was last asked. */
function messagesOfForm(): array
{
    $mailbox = resolve(NotificationMailbox::class);
    $mailbox->flush();

    return array_values($mailbox->pull());
}

/** @return array{open: Closure(): Testable, mine: array<string, mixed>, theirs: array<string, mixed>, same: string, stored: Closure(): array<string, mixed>} */
function openTwice(string $form): array
{
    $page = static fn (string $class, mixed $record): Closure => static fn (): Testable => Livewire::test($class, ['record' => $record->getRouteKey()]);

    return match ($form) {
        'site' => (static function () use ($page): array {
            $site = Site::factory()->hasSiteDomains()->createOne(['name' => 'Before', 'order' => 1]);

            return [
                'open' => $page(EditSite::class, $site), 'mine' => ['name' => 'Mine'], 'theirs' => ['order' => 7], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $site->fresh()->name, 'order' => $site->fresh()->order],
            ];
        })(),
        'layout' => (static function () use ($page): array {
            $layout = Layout::factory()->createOne(['name' => 'Before', 'order' => 1]);

            return [
                'open' => $page(EditLayout::class, $layout), 'mine' => ['name' => 'Mine'], 'theirs' => ['order' => 7], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $layout->fresh()->name, 'order' => $layout->fresh()->order],
            ];
        })(),
        'media' => (static function () use ($page): array {
            $media = Media::factory()->model(Site::factory()->createOne())->createOne(['name' => 'Before']);

            return [
                'open' => $page(EditMedia::class, $media), 'mine' => ['name' => 'Mine'], 'theirs' => ['primary.meta.alt' => 'Theirs'], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $media->fresh()->name, 'primary.meta.alt' => data_get($media->fresh()->translations()->first(), 'meta.alt')],
            ];
        })(),
        'user' => (static function () use ($page): array {
            $user = User::factory()->createOne(['name' => 'Before', 'email' => 'before@example.com']);

            return [
                'open' => $page(EditUser::class, $user), 'mine' => ['name' => 'Mine'], 'theirs' => ['email' => 'theirs@example.com'], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $user->fresh()->name, 'email' => $user->fresh()->email],
            ];
        })(),
        'role' => (static function () use ($page): array {
            $role = Role::findOrCreate('content_manager', 'web');

            return [
                'open' => $page(EditRole::class, $role), 'mine' => ['name' => 'Mine'], 'theirs' => ['select_all' => true], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $role->refresh()->name, 'select_all' => $role->permissions()->exists()],
            ];
        })(),
        'settings' => (static function (): array {
            storeSetting('allowed_remote_image_domains', ['before.example']);
            storeSetting('allow_relative_image_urls', false);

            return [
                'open' => static fn (): Testable => Livewire::test(SettingsPage::class),
                'mine' => ['core.allowed_remote_image_domains' => ['Mine']], 'theirs' => ['core.allow_relative_image_urls' => true], 'same' => 'core.allowed_remote_image_domains',
                'stored' => static fn (): array => [
                    'core.allowed_remote_image_domains' => decodedSettingPayload('core', 'allowed_remote_image_domains'),
                    'core.allow_relative_image_urls' => decodedSettingPayload('core', 'allow_relative_image_urls'),
                ],
            ];
        })(),
        'window' => (static function (): array {
            $language = Language::factory()->createOne(['name' => 'Before', 'order' => 1]);

            return [
                'open' => static fn (): Testable => Livewire::test(AdminSurfaceLookup::resource(ResourceEnum::Language)::getPages()['index']->getPage())
                    ->mountAction(TestAction::make('edit')->table($language)),
                'mine' => ['name' => 'Mine'], 'theirs' => ['order' => 7], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $language->fresh()->name, 'order' => $language->fresh()->order],
            ];
        })(),
        'related window' => (static function (): array {
            $theme = Theme::factory()->createOne(['name' => 'Before', 'custom_css' => null]);
            $site = Site::factory()->hasSiteDomains()->createOne(['theme_id' => $theme->getKey()]);

            return [
                'open' => static fn (): Testable => Livewire::test(ListSites::class)->mountAction(TestAction::make('edit-theme')->table($site)),
                'mine' => ['name' => 'Mine'], 'theirs' => ['key' => 'theirs'], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $theme->refresh()->name, 'key' => $theme->key],
            ];
        })(),
        'pencil' => (static function () use ($page): array {
            $theme = Theme::factory()->createOne(['name' => 'Before', 'custom_css' => null]);
            $site = Site::factory()->hasSiteDomains()->createOne(['theme_id' => $theme->getKey()]);

            return [
                'open' => static fn (): Testable => $page(EditSite::class, $site)()->mountAction(TestAction::make('editOption')->schemaComponent('theme_id', schema: 'form')),
                'mine' => ['name' => 'Mine'], 'theirs' => ['key' => 'theirs'], 'same' => 'name',
                'stored' => static fn (): array => ['name' => $theme->refresh()->name, 'key' => $theme->key],
            ];
        })(),
        'type pencil' => (static function () use ($page): array {
            $type = Blueprint::factory()->page()->createOne(['admin' => ['notes' => 'Before'], 'meta' => ['disable_visit_logs' => false]]);
            $record = Page::factory()->type($type)->createOne();

            return [
                'open' => static fn (): Testable => $page(EditPage::class, $record)()->mountAction(TestAction::make('editOption')->schemaComponent('blueprint_id', schema: 'form')),
                'mine' => ['admin.notes' => 'Mine'], 'theirs' => ['meta.disable_visit_logs' => true], 'same' => 'admin.notes',
                'stored' => static fn (): array => ['admin.notes' => $type->refresh()->admin['notes'] ?? null, 'meta.disable_visit_logs' => $type->getMeta('disable_visit_logs')],
            ];
        })(),
        default => throw new InvalidArgumentException($form),
    };
}

/** Stores a setting as a program does, with nobody signed in. */
function storeSetting(string $name, mixed $value): void
{
    $person = auth()->user();
    throw_unless($person instanceof User, LogicException::class);
    auth()->logout();
    app()->forgetInstance(CoreSettings::class);
    resolve(CoreSettings::class)->fill([$name => $value])->save();
    app()->forgetInstance(CoreSettings::class);
    test()->actingAs($person);
}

/** @param  array<string, mixed>  $words */
function typeAndSave(Testable $form, array $words): Testable
{
    app()->forgetInstance(CoreSettings::class);
    $window = $form->instance()->mountedActions !== [];

    foreach ($words as $field => $value) {
        $form->set(($window ? 'mountedActions.0.data.' : 'data.') . $field, $value);
    }

    return $window ? $form->callMountedAction() : $form->call('save');
}

function saveMineAnyway(Testable $form): Testable
{
    app()->forgetInstance(CoreSettings::class);

    return $form->instance()->mountedActions !== []
        ? $form->callMountedAction(['mineAnyway' => true])
        : $form->dispatch('capell-save-mine-anyway', form: $form->id());
}

dataset('forms', ['site', 'layout', 'media', 'user', 'role', 'settings', 'window', 'related window', 'pencil', 'type pencil']);

it('keeps what somebody else saved, and saves what this person changed', function (string $name): void {
    $form = openTwice($name);
    $mine = $form['open']();
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), $form['theirs'])->assertHasNoErrors());
    messagesOfForm();

    typeAndSave($mine, $form['mine'])->assertHasNoErrors();

    expect($form['stored']())->toEqual([...$form['mine'], ...$form['theirs']])
        ->and(array_column(messagesOfForm(), 'status'))->toBe(['success']);
})->with('forms');

it('asks before it replaces what somebody else wrote in the same field', function (string $name): void {
    $form = openTwice($name);
    $isList = is_array($form['mine'][$form['same']]);
    $theirWords = [$form['same'] => $isList ? ['Theirs'] : 'Theirs'];
    $mine = $form['open']();
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), [...$theirWords, ...$form['theirs']])->assertHasNoErrors());
    messagesOfForm();

    typeAndSave($mine, $form['mine'])->assertOk()->assertNoRedirect();

    $asked = messagesOfForm();
    $place = ($mine->instance()->mountedActions !== [] ? 'mountedActions.0.data.' : 'data.') . $form['same'];

    expect($form['stored']())->toEqual([...$theirWords, ...$form['theirs']])
        ->and(data_get($mine->instance(), $place))->toEqual($form['mine'][$form['same']])
        ->and($asked)->toHaveCount(1)
        ->and($asked[0]['title'])->toContain('Anna Colleague')->toContain((string) now()->year)
        ->and(array_column($asked[0]['actions'], 'label'))->toContain(__('capell-admin::button.see_newer_save'))
        ->and($asked[0]['actions'][0]['url'])->not->toBeEmpty();

    // The rest of what the other person changed stays, whatever the answer is.
    saveMineAnyway($mine)->assertHasNoErrors();

    expect($form['stored']())->toEqual([...$form['mine'], ...$form['theirs']]);
})->with('forms');

it('asks again when somebody saved once more after the question', function (string $name): void {
    $form = openTwice($name);
    $isList = is_array($form['mine'][$form['same']]);
    $words = static fn (string $words): array => [$form['same'] => $isList ? [$words] : $words];
    $mine = $form['open']();
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), $words('Theirs')));
    typeAndSave($mine, $form['mine']);
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), $words('Theirs, later')));
    messagesOfForm();

    saveMineAnyway($mine);

    expect($form['stored']()[$form['same']])->toEqual($words('Theirs, later')[$form['same']])
        ->and(messagesOfForm()[0]['title'])->toContain('Anna Colleague');
})->with(['site', 'settings', 'window']);

it('asks before it replaces a password somebody else has just set', function (): void {
    $user = User::factory()->createOne();
    $open = static fn (): Testable => Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
    $words = static fn (string $password): array => ['password' => $password, 'password_confirmation' => $password];
    $mine = $open();
    asPerson($this->anna, static fn (): Testable => typeAndSave($open(), $words('Their-new-password-1'))->assertHasNoErrors());
    messagesOfForm();

    // The field opens empty in every form, so only what is stored behind it can tell.
    typeAndSave($mine, $words('My-new-password-1'))->assertOk();

    expect(Hash::check('Their-new-password-1', $user->refresh()->getAuthPassword()))->toBeTrue()
        ->and(messagesOfForm()[0]['title'] ?? null)->toContain('Anna Colleague');

    saveMineAnyway($mine)->assertHasNoErrors();

    expect(Hash::check('My-new-password-1', $user->refresh()->getAuthPassword()))->toBeTrue();
});

it('does not save the same password again with the next change', function (): void {
    $user = User::factory()->createOne();
    $open = static fn (): Testable => Livewire::test(EditUser::class, ['record' => $user->getRouteKey()]);
    $words = static fn (string $password): array => ['password' => $password, 'password_confirmation' => $password];
    $mine = typeAndSave($open(), $words('My-new-password-1'))->assertHasNoErrors();
    asPerson($this->anna, static fn (): Testable => typeAndSave($open(), $words('Their-new-password-1'))->assertHasNoErrors());
    messagesOfForm();

    typeAndSave($mine, ['name' => 'Mine'])->assertHasNoErrors();

    expect(array_column(messagesOfForm(), 'status'))->toBe(['success'])
        ->and($user->refresh()->name)->toBe('Mine')
        ->and(Hash::check('Their-new-password-1', $user->getAuthPassword()))->toBeTrue();
});

it('saves another change after a person changed their own password', function (): void {
    $me = test()->authenticatedUser();
    $me->forceFill(['password' => Hash::make('Old-password-1')])->save();
    $form = Livewire::test(EditUser::class, ['record' => $me->getRouteKey()]);

    typeAndSave($form, ['current_password' => 'Old-password-1', 'password' => 'My-new-password-1', 'password_confirmation' => 'My-new-password-1'])->assertHasNoErrors();
    typeAndSave($form, ['name' => 'Another name'])->assertHasNoErrors();

    expect($me->refresh()->name)->toBe('Another name')
        ->and(Hash::check('My-new-password-1', $me->getAuthPassword()))->toBeTrue();
});

it('holds the record of a role or a person until its save is stored', function (string $form): void {
    // The panel's own setting is off, and a lock outside a transaction is gone at once.
    $levels = [];
    $opened = openTwice($form);
    $mine = $opened['open']();
    $before = DB::transactionLevel();
    $model = $form === 'role' ? Role::class : User::class;
    $model::saving(static function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    typeAndSave($mine, $opened['mine'])->assertHasNoErrors();

    expect($levels[0] ?? null)->toBe($before + 1);
})->with(['role', 'user']);

it('goes on from its own save', function (string $name): void {
    $form = openTwice($name);
    $mine = $form['open']();
    typeAndSave($mine, $form['mine'])->assertHasNoErrors();
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), [$form['same'] => 'Theirs'])->assertHasNoErrors());
    messagesOfForm();

    // Nothing of mine is new, so theirs stays without a question.
    typeAndSave($mine, [])->assertHasNoErrors();

    expect($form['stored']()[$form['same']])->toBe('Theirs')
        ->and(array_column(messagesOfForm(), 'status'))->toBe(['success']);
})->with(['site', 'layout', 'media', 'user', 'role']);

it('asks nobody about a setting that a program stored', function (): void {
    $form = openTwice('settings');
    $mine = $form['open']();
    storeSetting('allowed_remote_image_domains', ['program.example']);
    storeSetting('allow_relative_image_urls', true);

    typeAndSave($mine, $form['mine'])->assertHasNoErrors();

    expect($form['stored']())->toEqual([...$form['mine'], ...$form['theirs']])
        ->and(array_column(messagesOfForm(), 'status'))->toBe(['success']);
});

it('notes who changed which setting, without the value', function (): void {
    typeAndSave(openTwice('settings')['open'](), ['core.allowed_remote_image_domains' => ['secret.example']]);

    $entries = Activity::query()->with('causer')->where('log_name', 'settings')->get();
    $entry = $entries->sole(static fn (Activity $entry): bool => data_get($entry->properties, 'settings') === ['core.allowed_remote_image_domains']);

    expect($this->me->is($entry->causer))->toBeTrue()
        ->and(json_encode(Activity::query()->get()->toArray()))->not->toContain('secret.example');
});

it('keeps an address somebody else added to the site', function (): void {
    $site = Site::factory()->hasSiteDomains()->createOne();
    $mine = Livewire::test(EditSite::class, ['record' => $site->getRouteKey()]);
    $added = SiteDomain::factory()->site($site)->createOne();

    typeAndSave($mine, ['name' => 'Mine'])->assertHasNoErrors();

    expect($site->fresh()->name)->toBe('Mine')
        ->and($added->fresh())->not->toBeNull();
});

it('says that it was this person, in another tab', function (): void {
    $form = openTwice('site');
    $mine = $form['open']();
    typeAndSave($form['open'](), ['name' => 'Other tab']);
    messagesOfForm();

    typeAndSave($mine, $form['mine']);

    $title = messagesOfForm()[0]['title'];
    expect($title)->not->toContain('Me ')
        ->and(str_starts_with((string) $title, Str::before(__('capell-admin::message.newer_form_save_own'), ':time')))->toBeTrue()
        ->and($form['stored']()['name'])->toBe('Other tab');
});

it('names nobody when it cannot know who it was', function (): void {
    $form = openTwice('user');
    $mine = $form['open']();
    asPerson($this->anna, static fn (): Testable => typeAndSave($form['open'](), ['name' => 'Theirs']));
    Cache::flush();
    messagesOfForm();

    typeAndSave($mine, $form['mine']);

    expect($form['stored']()['name'])->toBe('Theirs')
        ->and(messagesOfForm()[0]['title'])->not->toContain('Anna');
});

it('does not take an answer meant for another form, or one nobody was asked for', function (): void {
    $form = openTwice('site');
    $mine = $form['open']();
    $mine->set('data.name', 'Mine')
        ->dispatch('capell-save-mine-anyway', form: 'another')
        ->dispatch('capell-save-mine-anyway', form: $mine->id());

    expect($form['stored']()['name'])->toBe('Before');
});
