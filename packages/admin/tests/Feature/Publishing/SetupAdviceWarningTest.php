<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Filament\Livewire\PublishStatusPanel;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Admin\Filament\Resources\Pages\Actions\BulkPublishPagesBulkAction;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Admin\Filament\Resources\Pages\Pages\ListPages;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\FindSetupAdviceAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Enums\PublishVisibilityStateEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    CreateDefaultLanguagesAction::run(['en']);
    Queue::fake();
    $this->actingAsAdmin();
});

const ADVICE_ON_CONTACT = 'Give the best way to reach you first';

/** The Contact page as guided setup leaves it: a private draft with advice on what to write. */
function contactPageFromSetup(): Page
{
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey()]);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages, ['home']);
    MarkFreshInstallSitesAction::run();

    Livewire::test(GuidedSetup::class)
        ->fillForm(['presetKey' => 'service-business', 'siteName' => 'Hartley Bookings', 'pageSlugs' => ['contact']])
        ->call('createPages')
        ->assertSet('created', true);

    return $site->pages()->notHomePage()->sole();
}

it('warns before a page goes live that still shows the advice setup wrote, and still lets it go', function (): void {
    $page = contactPageFromSetup();

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
        ->mountAction('schedulePublish')
        ->assertMountedActionModalSee(ADVICE_ON_CONTACT)
        ->unmountAction()
        ->mountAction('save')
        ->assertMountedActionModalSee(ADVICE_ON_CONTACT);

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::draft);

    $editor->callMountedAction();

    expect($page->refresh()->publishVisibilityState())->toBe(PublishVisibilityStateEnum::published);
});

it('says nothing once the owner has typed their own words, before they are saved', function (): void {
    $page = contactPageFromSetup();
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
    $row = array_key_first($editor->get('data.translations'));

    $editor->set(sprintf('data.translations.%s.content', $row), '<p>Call us on 01273 555 019, Monday to Friday, nine to five.</p>')
        ->mountAction('save')
        ->assertMountedActionModalSee(__('capell-admin::impact.publish_description'))
        ->assertMountedActionModalDontSee(ADVICE_ON_CONTACT);
});

it('warns in the Publish panel and names the page when several are published at once', function (): void {
    $page = contactPageFromSetup();

    Livewire::test(PublishStatusPanel::class, ['recordClass' => Page::class, 'recordId' => $page->getKey()])
        ->mountAction('publishNow')
        ->assertMountedActionModalSee(ADVICE_ON_CONTACT);

    Livewire::test(ListPages::class)
        ->selectTableRecords([$page->getKey()])
        ->mountAction(TestAction::make((string) BulkPublishPagesBulkAction::getDefaultName())->table()->bulk())
        ->assertMountedActionModalSee('These pages still show advice on what to write: ' . $page->name);
});

it('finds the advice only on a page setup made, while one paragraph of it is left', function (): void {
    $page = contactPageFromSetup();
    $translation = $page->translations()->sole();
    $advice = (string) $translation->content;

    expect(FindSetupAdviceAction::run($page))->toStartWith(ADVICE_ON_CONTACT)
        // A text editor keeps the page as a document of nodes, and an owner may have bold words in between.
        ->and(FindSetupAdviceAction::run($page, ['type' => 'doc', 'content' => [['type' => 'text', 'text' => strip_tags($advice)]]]))->toStartWith(ADVICE_ON_CONTACT);

    $translation->update(['content' => '<h2>Get in touch</h2><p>Call us on 01273 555 019.</p>' . strstr($advice, '<h2>Where')]);
    expect(FindSetupAdviceAction::run($page))->toStartWith('Add your address');

    $translation->update(['content' => '<h2>Get in touch</h2><p>Call us on 01273 555 019.</p>']);
    expect(FindSetupAdviceAction::run($page))->toBeNull();

    $other = Page::factory()->site($page->site)->withTranslations()->createOne();
    $other->translations()->first()?->update(['content' => $advice]);
    expect(FindSetupAdviceAction::run($other))->toBeNull();
});
