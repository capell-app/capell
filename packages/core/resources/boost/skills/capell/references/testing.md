# Testing in Capell

## Contents

- [Test Infrastructure](#test-infrastructure)
- [Running Tests](#running-tests)
- [Pest Conventions in Capell](#pest-conventions-in-capell)
- [Factories](#factories)
- [Examples](#examples)
- [Before Committing](#before-committing)

## Test Infrastructure

Test your application's Capell pages, page types, widgets and Actions with your own Pest or PHPUnit suite under `tests/`. Capell's models ship factories, so tests can seed sites, languages, pages and layouts without fixtures. Use Laravel's `RefreshDatabase` for tests that write to the database.

## Running Tests

```bash
# Whole suite
php artisan test --compact

# One file or one test
php artisan test --compact tests/Feature/ServicePageTest.php
php artisan test --compact --filter=renders_the_service_page
```

## Pest Conventions in Capell

### Action Boundaries

Test Actions directly with `MyAction::run($input)` when the Action owns the behavior.

When another surface only delegates to an Action, such as an Artisan command, controller, job, Filament page, or Livewire component, do not repeat the Action's full behavior there. Give the Action `Lorisleiva\Actions\Concerns\AsFake` when it needs to be faked in tests, then use the Laravel Actions helpers:

```php
MyAction::shouldRun()
    ->once()
    ->withArgs(fn (InputData $input): bool => $input->siteUrl === 'https://example.test')
    ->andReturn($result);

$this->artisan('capell:example')
    ->assertExitCode(Command::SUCCESS);
```

Use `shouldNotRun()` for early exits and `allowToRun()` when the test needs a spy while allowing the real implementation. Prefer these helpers over local fake classes and manual call counters unless the test needs a richer domain-specific double.

### Architecture Tests

```php
arch('actions use AsAction')
    ->expect('App\Actions')
    ->toUseTrait('Lorisleiva\Actions\Concerns\AsAction');
```

## Factories

Core's factories are in `vendor/capell-app/core/database/factories/`.

```php
$french = Language::factory()->french()->createOne();
$site = Site::factory()->withTranslations($french)->createOne(); // a title and a domain in each language

$page = Page::factory()->site($site)->withTranslations()->createOne(); // a title and an address in each language
$child = Page::factory()->parent($page)->withTranslations()->createOne();

Page::factory()->published()->createOne(); // on the site now
Page::factory()->pending()->createOne(); // on the site from a later date
Page::factory()->expired()->createOne(); // no longer on the site
```

- A page keeps its words in `translations` and its address in `page_urls`. Without `withTranslations()` it has no title and no address.
- The factories pick a random domain, and at times a path in front of the page's address. Request `$page->pageUrl->full_url`, or name the scheme, domain and path yourself.
- Before a test requests a page, call `$this->withoutVite()` and turn the HTML store off, as the first example under [Public Pages](#public-pages) does. The test then needs no built assets and never gets a page an earlier test stored.

## Examples

### Pages and Their Addresses

```php
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;

describe('Service pages', function (): void {
    beforeEach(function (): void {
        $this->site = Site::factory()->withTranslations()->createOne();
    });

    it('puts a page at its own address', function (): void {
        $page = Page::factory()
            ->site($this->site)
            ->withTranslations(data: ['title' => 'Our services'], slug: 'our-services')
            ->createOne();

        expect($page->translation->title)->toBe('Our services')
            ->and($page->pageUrl->url)->toBe('/our-services');
    });
});
```

### Public Pages

```php
beforeEach(function (): void {
    $this->withoutVite(); // no built assets needed

    // Ask for the page as it is now, never for one an earlier test stored
    config()->set('capell-frontend.html_cache', false);
    config()->set('capell-frontend.write_html_cache', false);
});

it('shows the services page', function (): void {
    $page = Page::factory()
        ->published()
        ->withTranslations(data: ['title' => 'Our services'])
        ->createOne();

    $this->get($page->pageUrl->full_url)
        ->assertOk()
        ->assertSee('Our services');
});

it('hides a page outside its publish dates', function (string $state): void {
    $page = Page::factory()->{$state}()->withTranslations()->createOne();

    $this->get($page->pageUrl->full_url)->assertNotFound();
})->with(['pending', 'expired']);
```

### Several Sites

```php
it('keeps each site on its own domain', function (): void {
    foreach (['bakery.test' => 'Bread', 'garage.test' => 'Tyres'] as $domain => $title) {
        $site = Site::factory()
            ->withTranslations(siteDomainData: ['scheme' => 'https', 'domain' => $domain, 'path' => null, 'default' => true])
            ->createOne();

        Page::factory()->site($site)->published()->withTranslations(data: ['title' => $title], slug: 'offers')->createOne();
    }

    $this->get('https://bakery.test/offers')->assertSee('Bread')->assertDontSee('Tyres');
    $this->get('https://garage.test/offers')->assertSee('Tyres')->assertDontSee('Bread');
});
```

### Admin Pages

```php
use App\Models\User;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutVite(); // no built assets needed

    $admin = User::factory()->createOne();
    // From HasSitePermissions, which the install adds to your User model
    $admin->assignGlobalRole(config('capell.roles.super_admin'));

    $this->actingAs($admin);
});

it('opens the page list', function (): void {
    $this->get(PageResource::getUrl('index'))->assertOk();
});

it('creates a page', function (): void {
    $site = Site::factory()->withTranslations()->createOne();
    $layout = Layout::factory()->createOne();
    Blueprint::factory()->page()->default()->createOne();

    Livewire::test(CreatePage::class)
        ->set('data.site_id', $site->id)
        ->set('data.translations', [
            'first' => ['language_id' => $site->language_id, 'title' => 'New page', 'meta' => ['slug' => 'new-page']],
        ])
        ->fillForm(['name' => 'New page', 'layout_id' => $layout->id])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Page::query()->where('name', 'New page')->sole()->pageUrl->url)->toBe('/new-page');
});
```

## Before Committing

```bash
vendor/bin/pint --dirty
php artisan test --compact
php artisan capell:doctor
```
