<?php

declare(strict_types=1);

use Capell\Admin\Filament\Actions\CreateAction;
use Capell\Admin\Filament\Components\Tables\Actions\ReplicateAction;
use Capell\Admin\Filament\Resources\Languages\LanguageResource;
use Capell\Admin\Filament\Resources\Languages\Pages\ManageLanguages;
use Capell\Admin\Filament\Resources\Sites\SiteResource;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Models\Contracts\FilamentUser;
use Filament\Notifications\Notification;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Collection as SupportCollection;
use Livewire\Livewire;

use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\assertDatabaseMissing;
use function Pest\Laravel\assertSoftDeleted;

uses(CreatesAdminUser::class)
    ->group('language');

beforeEach(function (): void {
    test()->actingAsAdmin();
});

/** @param SupportCollection<int, int> $assignedSiteIds */
function createScopedUserForManageLanguagesTest(SupportCollection $assignedSiteIds): Authenticatable
{
    $user = new class extends Authenticatable implements FilamentUser
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        /** @var SupportCollection<int, int> */
        public SupportCollection $assignedSiteIds;

        protected $table = 'users';

        public function canAccessPanel(Panel $panel): bool
        {
            return true;
        }

        public function isGlobalAdmin(): bool
        {
            return false;
        }

        public function hasRole(string $role): bool
        {
            return true;
        }

        /** @return SupportCollection<int, int> */
        public function getAssignedSiteIds(): SupportCollection
        {
            return $this->assignedSiteIds;
        }
    };

    $user->forceFill([
        'name' => 'Scoped User',
        'email' => fake()->unique()->safeEmail(),
        'password' => bcrypt('password'),
    ]);
    $user->assignedSiteIds = $assignedSiteIds;

    return $user;
}

it('can list languages', function (): void {
    $languages = Language::factory()->count(5)->create();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords($languages->count())
        ->assertCanSeeTableRecords($languages);
});

it('has documentation-aligned subheading', function (): void {
    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertSee(__('capell-admin::generic.language_info'));
});

it('create language form exposes ordering guidance', function (): void {
    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->mountAction('create')
        ->assertSchemaComponentVisible('order')
        ->assertMountedActionModalSee(__('capell-admin::generic.language_order_info'));

    expect(__('capell-admin::generic.language_order_info'))
        ->not->toBe('capell-admin::generic.language_order_info');
});

it('can search languages', function (): void {
    $languages = Language::factory()
        ->count(3)
        ->sequence(fn (Sequence $sequence): array => ['name' => sprintf('Language(%d)', $sequence->index)])
        ->create();

    $name = $languages->random()->name;

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(3)
        ->searchTable($name)
        ->assertCanSeeTableRecords($languages->where('name', $name))
        ->assertCanNotSeeTableRecords($languages->where('name', '!=', $name));
});

it('can sort languages', function (): void {
    $languages = Language::factory()->count(10)->create();

    $sorted = Language::query()->orderBy('name')->pluck('id');

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords($languages->count())
        ->sortTable('name')
        ->assertCanSeeTableRecords($sorted, inOrder: true);
});

it('can replicate language', function (): void {
    $language = Language::factory()->createOne();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(
            TestAction::make(ReplicateAction::class)->table($language),
            data: [
                'name' => $language->name . ' (copy)',
                'code' => $language->code . '-copy',
                'locale' => $language->locale . '-copy',
                'flag' => $language->flag,
                'order' => $language->order,
            ],
        );

    assertDatabaseHas('languages', [
        'name' => $language->name . ' (copy)',
        'code' => $language->code . '-copy',
        'locale' => $language->locale . '-copy',
        'flag' => $language->flag,
        'order' => $language->order,
    ]);
});

it('can create language', function (): void {
    $language = Language::factory()->make();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(0)
        ->callAction(
            CreateAction::class,
            data: [
                'name' => $language->name,
                'code' => $language->code,
                'locale' => $language->locale,
                'flag' => $language->flag,
                'order' => $language->order,
            ],
        )
        ->assertCountTableRecords(1);

    assertDatabaseHas('languages', [
        'name' => $language->name,
        'code' => $language->code,
        'locale' => $language->locale,
        'flag' => $language->flag,
        'order' => $language->order,
    ]);
});

it('can create language and setup for site', function (): void {
    $language = Language::factory()->createOne();

    $site = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->default()
        ->create();

    // Generate a unique code ≤12 chars (e.g. 'test' + 8 hex chars = 12)
    do {
        $uniqueCode = 'test' . bin2hex(random_bytes(4));
    } while (strlen($uniqueCode) > 12 || Language::query()->where('code', $uniqueCode)->exists());

    $languageData = Language::factory()->make([
        'code' => $uniqueCode,
    ]);

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->mountAction('create')
        ->fillForm([
            'name' => $languageData->name,
            'code' => $languageData->code,
            'locale' => $languageData->locale,
            'flag' => $languageData->flag,
            'order' => $languageData->order,
            'setup' => true,
            'setup_sites' => [$site->id],
        ])
        ->callMountedAction();

    $newLanguage = expectPresent(Language::query()->firstWhere('code', $languageData->code));

    expect($newLanguage)
        ->name->toBe($languageData->name)
        ->code->toBe($languageData->code)
        ->locale->toBe($languageData->locale)
        ->flag->toBe($languageData->flag)
        ->order->toBe($languageData->order);

    // Assert site has language
    assertDatabaseHas('translations', [
        'translatable_type' => 'site',
        'translatable_id' => $site->id,
        'language_id' => $newLanguage->id,
    ]);

    assertDatabaseHas('site_domains', [
        'site_id' => $site->id,
        'language_id' => $newLanguage->id,
    ]);
});

it('rejects language setup sites outside the current actor scope', function (): void {
    $baseLanguage = Language::factory()->createOne();
    $assignedSite = Site::factory()
        ->state(['language_id' => $baseLanguage->id])
        ->has(SiteDomain::factory()->state(['language_id' => $baseLanguage->id]))
        ->create();
    $otherSite = Site::factory()
        ->state(['language_id' => $baseLanguage->id])
        ->has(SiteDomain::factory()->state(['language_id' => $baseLanguage->id]))
        ->create();

    test()->actingAs(createScopedUserForManageLanguagesTest(collect([$assignedSite->getKey()])));

    $languageData = Language::factory()->make([
        'code' => 'scope' . bin2hex(random_bytes(3)),
    ]);

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->callAction(
            CreateAction::class,
            data: [
                'name' => $languageData->name,
                'code' => $languageData->code,
                'locale' => $languageData->locale,
                'flag' => $languageData->flag,
                'order' => $languageData->order,
                'setup' => true,
                'setup_sites' => [$assignedSite->getKey(), $otherSite->getKey()],
            ],
        )
        ->assertHasFormErrors([
            'setup_sites.1',
        ]);

    assertDatabaseMissing('languages', [
        'code' => $languageData->code,
    ]);
});

it('scopes language site counts for non-global users', function (): void {
    $language = Language::factory()->createOne();
    $assignedSite = Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();
    Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->state(['language_id' => $language->id]))
        ->create();

    test()->actingAs(createScopedUserForManageLanguagesTest(collect([$assignedSite->getKey()])));

    $languageWithCount = LanguageResource::getEloquentQuery()->firstWhere('id', $language->getKey());

    expect($languageWithCount?->getAttribute('sites_count'))->toBe(1);
});

it('counts a site once when several of its domains use the language', function (): void {
    $language = Language::factory()->createOne();
    Site::factory()
        ->state(['language_id' => $language->id])
        ->has(SiteDomain::factory()->count(3)->state(['language_id' => $language->id]))
        ->create();

    $languageWithCount = LanguageResource::getEloquentQuery()->firstWhere('id', $language->getKey());

    expect($languageWithCount?->getAttribute('sites_count'))->toBe(1);
});

it('can not create language', function (): void {
    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->callAction(
            CreateAction::class,
            data: [
                'name' => '',
                'code' => '',
                'locale' => '',
                'flag' => '',
                'order' => '',
            ],
        )
        ->assertHasFormErrors([
            'name' => ['required'],
            'code' => ['required'],
            'locale' => ['required'],
            'flag' => ['required'],
            'order' => ['required'],
        ])
        ->assertCountTableRecords(0);
});

it('can update language', function (): void {
    $language = Language::factory()->createOne();

    $newLanguage = Language::factory()->make();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->callAction(
            TestAction::make(EditAction::class)->table($language),
            data: [
                'name' => $newLanguage->name,
                'code' => $newLanguage->code,
                'locale' => $newLanguage->locale,
                'flag' => $newLanguage->flag,
                'meta' => [
                    'rtl' => true,
                ],
                'order' => $newLanguage->order,
                'default' => true,
                'status' => '0',
            ],
        )
        ->assertHasNoFormErrors();

    expect($language->refresh())
        ->name->toBe($newLanguage->name)
        ->code->toBe($newLanguage->code)
        ->locale->toBe($newLanguage->locale)
        ->flag->toBe($newLanguage->flag)
        ->meta->toMatchArray(['rtl' => true])
        ->order->toBe($newLanguage->order)
        ->default->toBeTrue()
        ->status->toBeFalse();
});

it('can not update language', function (): void {
    $language = Language::factory()->createOne();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->callAction(
            TestAction::make(EditAction::class)->table($language),
            data: [
                'name' => '',
                'code' => '',
                'locale' => '',
                'flag' => '',
                'order' => '',
            ],
        )
        ->assertHasFormErrors([
            'name' => ['required'],
            'code' => ['required'],
            'locale' => ['required'],
            'flag' => ['required'],
            'order' => ['required'],
        ]);
});

it('can delete language', function (): void {
    $language = Language::factory()->createOne();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(TestAction::make(DeleteAction::class)->table($language))
        ->assertCountTableRecords(0);

    assertSoftDeleted($language, ['id' => $language->id]);
});

it('can not delete language if it is used', function (): void {
    // The message is safe HTML, so the apostrophe in a name arrives as an entity.
    $language = Language::factory()->createOne(['name' => "Côte d'Ivoire"]);
    Site::factory()->language($language)->create();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->assertCountTableRecords(1)
        ->callAction(TestAction::make(DeleteAction::class)->table($language))
        ->assertNotified(__(
            'capell-admin::message.language_not_deletable',
            ['name' => e($language->name)],
        ))
        ->assertCountTableRecords(1);

    assertDatabaseHas($language, ['id' => $language->id]);
});

it('tells the editor how many sites still use a language they cannot delete', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->language($language)->create();
    SiteDomain::factory()->count(2)->recycle($site)->state(['language_id' => $language->id])->create();

    Livewire::test(ManageLanguages::class)
        ->callAction(TestAction::make(DeleteAction::class)->table($language))
        ->assertNotified(
            Notification::make('language_not_deletable')
                ->warning()
                ->title(__('capell-admin::message.language_not_deletable', ['name' => e($language->name)]))
                ->body('It is still used by 1 site.')
                ->actions([
                    Action::make('sites')
                        ->label(__('capell-admin::button.view_sites'))
                        ->button()
                        ->url(SiteResource::getUrl('index', ['filters[filter][language_id]' => $language->id])),
                ]),
        );
});

it('words the language in use notice for none, one and several sites', function (int $count, string $expected): void {
    expect(trans_choice('capell-admin::message.language_not_deletable_info', $count, ['count' => $count]))->toBe($expected);
})->with([
    [0, 'It is still used by sites or pages you cannot see.'],
    [1, 'It is still used by 1 site.'],
    [3, 'It is still used by 3 sites.'],
]);

it('can group delete languages', function (): void {
    $languages = Language::factory()
        ->sequence(fn (Sequence $sequence): array => ['code' => 'test-' . $sequence->index])
        ->count(5)->create();

    Livewire::test(ManageLanguages::class)
        ->assertSuccessful()
        ->selectTableRecords($languages)
        ->callAction(TestAction::make(DeleteBulkAction::class)->table()->bulk());

    foreach ($languages as $language) {
        assertSoftDeleted($language, ['id' => $language->id]);
    }
});

it('sets a fallback language for content that is not translated', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne();

    Livewire::test(ManageLanguages::class)
        ->callAction(
            TestAction::make(EditAction::class)->table($french),
            data: ['fallback_language_id' => $english->getKey()],
        )
        ->assertHasNoFormErrors();

    expect($french->refresh()->fallback_language_id)->toBe($english->getKey());
});

it('rejects a fallback language that is the language itself', function (): void {
    $french = Language::factory()->french()->createOne();

    Livewire::test(ManageLanguages::class)
        ->callAction(
            TestAction::make(EditAction::class)->table($french),
            data: ['fallback_language_id' => $french->getKey()],
        )
        ->assertHasFormErrors(['fallback_language_id']);

    expect($french->refresh()->fallback_language_id)->toBeNull();
});

it('rejects a fallback language that leads back to the language', function (): void {
    $english = Language::factory()->english()->createOne();
    $french = Language::factory()->french()->createOne(['fallback_language_id' => $english->getKey()]);

    Livewire::test(ManageLanguages::class)
        ->callAction(
            TestAction::make(EditAction::class)->table($english),
            data: ['fallback_language_id' => $french->getKey()],
        )
        ->assertHasFormErrors(['fallback_language_id']);

    expect($english->refresh()->fallback_language_id)->toBeNull();
});

it('fills in the usual locale for a language code, and leaves one that somebody typed', function (): void {
    $page = Livewire::test(ManageLanguages::class)->mountAction('create');

    foreach (['de' => 'de_DE', 'fr' => 'fr_FR', 'de-AT' => 'de_AT', 'en' => 'en_GB', 'sv' => null, 'cs' => 'cs_CZ'] as $code => $locale) {
        $page->fillForm(['code' => $code])->assertSchemaStateSet(['locale' => $locale]);
    }

    $page->fillForm(['locale' => 'de_CH'])->fillForm(['code' => 'de'])->assertSchemaStateSet(['locale' => 'de_CH']);
});

it('leaves the locale of a language that exists when its code changes', function (): void {
    $english = Language::factory()->english()->createOne(['locale' => 'en_GB']);

    Livewire::test(ManageLanguages::class)
        ->mountAction(TestAction::make(EditAction::class)->table($english))
        ->fillForm(['code' => 'uk'])
        ->assertSchemaStateSet(['code' => 'uk', 'locale' => 'en_GB']);
});
