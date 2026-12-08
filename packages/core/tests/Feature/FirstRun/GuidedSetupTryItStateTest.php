<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\BuildGuidedSetupSpecAction;
use Capell\Core\Actions\FirstRun\CloseGuidedSetupTryItAction;
use Capell\Core\Actions\FirstRun\CompleteGuidedSetupAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Actions\FirstRun\PublishGuidedSetupSiteAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupStateAction;
use Capell\Core\Actions\FirstRun\ResolveGuidedSetupTryItStateAction;
use Capell\Core\Contracts\Publishing\AuthorizesPublicationTransition;
use Capell\Core\Data\FirstRun\GuidedSetupInputData;
use Capell\Core\Data\Publishing\PublicationTransitionRequestData;
use Capell\Core\Enums\FirstRun\GuidedSetupTrack;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageRevision;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Fixtures\Models\User;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    // Anyone may publish, so these tests turn on what the step reads rather than on a role's permissions.
    app()->instance(AuthorizesPublicationTransition::class, new readonly class implements AuthorizesPublicationTransition
    {
        public function allows(PublicationTransitionRequestData $request): bool
        {
            return true;
        }
    });
});

function tryItSite(): Site
{
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey(), 'name' => 'My Laravel App']);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages, ['home']);
    MarkFreshInstallSitesAction::run();

    return $site->refresh();
}

/** One row of the page's history, as the editor and the rollback engine index them. */
function tryItRevision(Page $page, ?User $actor, bool $rollback = false): void
{
    PageRevision::query()->create([
        'page_uuid' => $page->uuid,
        'version' => (int) PageRevision::query()->where('page_uuid', $page->uuid)->max('version') + 1,
        'actor_id' => $actor?->getKey(),
        'summary' => $rollback ? 'Rolled back' : 'Edited',
        'is_rollback' => $rollback,
        'source' => $rollback ? 'rollback' : 'edit',
        'occurred_at' => now(),
    ]);
}

it('ticks publish, then a change by this person, then a restore after that change, each only once it happened', function (): void {
    $person = test()->createUserWithRole('super_admin');
    $someoneElse = test()->createUserWithRole('super_admin');
    $site = tryItSite();
    CompleteGuidedSetupAction::run(new GuidedSetupInputData('service-business', 'Hartley Bookings', pageSlugs: ['about']), $site);
    $home = ResolveGuidedSetupTryItStateAction::page($site->refresh());

    expect($home)->toBeInstanceOf(Page::class)
        ->and($home?->getKey())->toBe($site->pages()->homePage()->firstOrFail()->getKey());

    // A change and a restore before publishing do not count: the step is about the published page.
    tryItRevision($home, $person);
    tryItRevision($home, $person, rollback: true);
    expect(ResolveGuidedSetupTryItStateAction::run($site, $person)->toArray())
        ->toMatchArray(['published' => false, 'edited' => false, 'restored' => false]);

    $this->travel(1)->seconds();
    PublishGuidedSetupSiteAction::run($site, $person);
    $this->travel(1)->seconds();
    expect(ResolveGuidedSetupTryItStateAction::run($site->refresh(), $person)->toArray())
        ->toMatchArray(['published' => true, 'edited' => false, 'restored' => false]);

    // Someone else's change, or one with no person behind it, is not this person's.
    tryItRevision($home, $someoneElse);
    tryItRevision($home, null);
    expect(ResolveGuidedSetupTryItStateAction::run($site, $person)->edited)->toBeFalse();

    tryItRevision($home, $person);
    expect(ResolveGuidedSetupTryItStateAction::run($site, $person)->toArray())
        ->toMatchArray(['published' => true, 'edited' => true, 'restored' => false]);

    tryItRevision($home, $person, rollback: true);
    $state = ResolveGuidedSetupTryItStateAction::run($site, $person);

    expect($state->restored)->toBeTrue()
        ->and($state->complete())->toBeTrue();
});

it('keeps the last step open after publishing until it is closed, and only for that site', function (): void {
    $person = test()->createUserWithRole('super_admin');
    $site = tryItSite();
    CompleteGuidedSetupAction::run(new GuidedSetupInputData('service-business', 'Hartley Bookings', pageSlugs: ['about']), $site);

    expect(ResolveGuidedSetupStateAction::make()->awaitingTryIt($person))->toBeNull();

    PublishGuidedSetupSiteAction::run($site->refresh(), $person);

    expect(ResolveGuidedSetupStateAction::make()->awaitingTryIt($person)?->getKey())->toBe($site->getKey());

    CloseGuidedSetupTryItAction::run($site->refresh());

    expect(ResolveGuidedSetupStateAction::make()->awaitingTryIt($person))->toBeNull()
        ->and(data_get($site->refresh()->meta, 'guided_setup.try_it_closed_at'))->not->toBeNull();
});

it('makes exactly one private sample page on the developer track, whatever pages the browser asks for', function (): void {
    $site = tryItSite();
    $before = Page::query()->where('site_id', $site->getKey())->pluck('id')->all();

    CompleteGuidedSetupAction::run(new GuidedSetupInputData('', 'Hartley Bookings', pageSlugs: ['about', 'contact'], track: GuidedSetupTrack::Developer), $site);

    $site->refresh();
    $created = Page::query()->where('site_id', $site->getKey())->whereNotIn('id', $before)->get();
    $sample = ResolveGuidedSetupTryItStateAction::page($site);

    expect($created)->toHaveCount(1)
        ->and(ResolveGuidedSetupStateAction::isPrivateDraft($created->firstOrFail()))->toBeTrue()
        ->and($sample?->getKey())->toBe($created->firstOrFail()->getKey())
        ->and(data_get($site->meta, 'guided_setup.track'))->toBe('developer')
        ->and(collect(BuildGuidedSetupSpecAction::developerSample()->spec['pages'])->pluck('slug')->all())
        ->toBe([BuildGuidedSetupSpecAction::HOME_SLUG, BuildGuidedSetupSpecAction::DEVELOPER_SAMPLE_SLUG]);
});

it('never reopens the step for a site set up and published before the step existed', function (): void {
    $person = test()->createUserWithRole('super_admin');
    $site = tryItSite();
    CompleteGuidedSetupAction::run(new GuidedSetupInputData('service-business', 'Hartley Bookings', pageSlugs: ['about']), $site);
    PublishGuidedSetupSiteAction::run($site->refresh(), $person);
    $meta = $site->refresh()->meta;
    data_forget($meta, 'guided_setup.try_it_page_uuid');
    $site->forceFill(['meta' => $meta])->save();

    expect(ResolveGuidedSetupTryItStateAction::page($site))->toBeNull()
        ->and(ResolveGuidedSetupTryItStateAction::isOpen($site))->toBeFalse()
        ->and(ResolveGuidedSetupStateAction::make()->awaitingTryIt($person))->toBeNull();
});
