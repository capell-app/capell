<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\SiteHealthPage;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Support\SlowPages\AdminScreenRequestSubject;
use Capell\Core\Actions\SlowPages\ListSlowPagesAction;
use Capell\Core\Enums\Diagnostics\SlowPageKind;
use Capell\Core\Models\Site;
use Capell\Core\Models\SlowPageDay;
use Capell\Core\Support\SlowPages\RequestMeter;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    Permission::findOrCreate('View:SiteHealthPage', 'web');
});

/** @param  array<string, mixed>  $values */
function slowPageLine(array $values = []): SlowPageDay
{
    return SlowPageDay::query()->create([
        'day' => now('UTC')->toDateString(),
        'subject_key' => sha1($values['name'] ?? 'page'),
        'kind' => SlowPageKind::Visitor->value,
        'name' => 'page',
        'label' => 'Opening hours',
        'link' => 'https://example.test/opening-hours',
        'hits' => 4,
        'total_ms' => 8000,
        'worst_ms' => 5800,
        'database_ms' => 400,
        'queries' => 420,
        'repeats' => 48,
        'repeated_query' => 'select count(*) from extensions where composer_name = ?',
        'peak_memory' => 90 * 1048576,
        ...$values,
    ]);
}

it('says nothing about slow pages while there are none', function (): void {
    test()->actingAsAdmin();

    Livewire::test(SiteHealthPage::class)->assertDontSee(__('capell-admin::slow_pages.heading'));
});

it('lists a slow page in plain words, and hides it once it is mended', function (): void {
    test()->actingAsAdmin();
    slowPageLine(['not_stored' => 'sets_cookie']);

    $screen = Livewire::test(SiteHealthPage::class)
        ->assertSee(__('capell-admin::slow_pages.show'))
        ->assertSee('Opening hours')
        ->assertSee('2.0 s')
        ->assertSee('5.8 s')
        ->assertSee('105 questions')
        ->assertSee('12 of them the same')
        ->assertSee('cookie')
        ->assertSee('Cloudflare')
        ->assertSeeHtml('href="https://example.test/opening-hours"');

    $screen->call('mendSlowPage', sha1('page'), 'Opening hours')
        ->assertDontSee('105 questions')
        ->assertDontSee(__('capell-admin::slow_pages.show'));
});

it('shows the query and the route to developers only', function (): void {
    slowPageLine();

    test()->actingAs(test()->createUser()->givePermissionTo('View:SiteHealthPage'));
    Livewire::test(SiteHealthPage::class)->assertSee('Opening hours')->assertDontSee('composer_name');

    $this->actingAsDeveloper();
    Livewire::test(SiteHealthPage::class)->assertSee('composer_name');
});

it('shows and mends the pages of the chosen site only', function (): void {
    test()->actingAsAdmin();
    [$mine, $other] = [Site::factory()->createOne(), Site::factory()->createOne()];
    slowPageLine(['name' => 'mine', 'label' => 'Page of my site', 'site_id' => $mine->getKey()]);
    slowPageLine(['name' => 'other', 'label' => 'Page of the other site', 'site_id' => $other->getKey()]);

    Livewire::test(SiteHealthPage::class)
        ->set('selectedSiteId', $mine->getKey())
        ->assertSee('Page of my site')
        ->assertDontSee('Page of the other site')
        ->call('mendSlowPage', sha1('other'), 'x');

    expect(SlowPageDay::query()->where('subject_key', sha1('other'))->exists())->toBeTrue();
});

it('lets nobody mend a page after losing Site health', function (): void {
    slowPageLine();
    $user = test()->createUser()->givePermissionTo('View:SiteHealthPage');
    test()->actingAs($user);
    $screen = Livewire::test(SiteHealthPage::class);

    $user->revokePermissionTo('View:SiteHealthPage');
    test()->actingAs($user->fresh());

    $screen->call('mendSlowPage', sha1('page'), 'x')->assertForbidden();
    expect(SlowPageDay::query()->count())->toBe(1);
});

it('counts a slow screen of the admin under its own name, with the limit of the admin', function (): void {
    resolve(RequestMeter::class)->listen(resolve(Dispatcher::class));
    test()->actingAsAdmin();

    $this->call('GET', SiteHealthPage::getUrl(), server: ['REQUEST_TIME_FLOAT' => microtime(true) - 4])->assertOk();

    $pages = resolve(ListSlowPagesAction::class)->handle();

    expect($pages)->toHaveCount(1)
        ->and($pages[0]->kind)->toBe(SlowPageKind::Admin);

    Livewire::test(SiteHealthPage::class)
        ->assertSee(SiteHealthPage::getNavigationLabel() . ',')
        ->assertSeeHtml('href="' . SiteHealthPage::getUrl() . '"');
});

it('names a save by its screen, without the record', function (): void {
    $path = ltrim((string) parse_url(PageResource::getUrl('edit', ['record' => 4711]), PHP_URL_PATH), '/');
    $request = Request::create('/livewire/update', Symfony\Component\HttpFoundation\Request::METHOD_POST, ['components' => [['snapshot' => json_encode(['memo' => ['name' => 'edit-page', 'path' => $path]])]]]);
    $request->setRouteResolver(static fn (): Route => new Route('POST', 'livewire/update', [])->name('default.livewire.update'));

    $subject = resolve(AdminScreenRequestSubject::class)->subject($request, new Response);

    expect($subject?->kind)->toBe(SlowPageKind::Admin)
        ->and($subject?->isUpdate)->toBeTrue()
        ->and($subject?->name)->toEndWith('pages.edit')
        ->and(json_encode($subject))->not->toContain('4711');
});
