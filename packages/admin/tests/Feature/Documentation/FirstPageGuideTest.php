<?php

declare(strict_types=1);

use Capell\Admin\Actions\CreateDefaultPagesAction;
use Capell\Admin\Enums\SaveButtonEnum;
use Capell\Admin\Enums\SaveMenuEnum;
use Capell\Admin\Filament\Pages\GuidedSetup;
use Capell\Core\Actions\CreateDefaultLanguagesAction;
use Capell\Core\Actions\FirstRun\MarkFreshInstallSitesAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

/** @return list<string> what the guide tells somebody to press */
function firstPageGuideButtons(string $text): array
{
    preg_match_all('/\b(?:select|choose|click|says|use)\s+\*\*([^*]+)\*\*/i', $text, $named);

    return array_values(array_unique($named[1]));
}

it('names only buttons that are there', function (): void {
    // Bug caught: the guide said "Save changes" after the button became "Save", and never said that visitors see it.
    $guide = (string) file_get_contents(dirname(__DIR__, 5) . '/docs/getting-started/create-your-first-page.md');
    $known = [
        ...array_map(static fn (SaveButtonEnum $button): string => $button->getLabel(), SaveButtonEnum::cases()),
        ...array_map(static fn (SaveMenuEnum $entry): string => $entry->getLabel(), SaveMenuEnum::cases()),
        (string) __('capell-admin::button.change'),
        (string) __('capell-admin::button.create'),
        (string) __('capell-admin::button.edit_as_html'),
        (string) __('capell-admin::button.new_page'),
        (string) __('capell-admin::button.preview'),
        (string) __('capell-admin::button.use_heading'),
        (string) __('capell-admin::button.use_new_title'),
        (string) __('capell-admin::button.visual_editor'),
        (string) __('capell-admin::event-sourcing.version_history'),
        (string) __('capell-admin::event-sourcing.rollback_action'),
        // What the Title says once it has a formatted heading.
        (string) __('capell-admin::form.heading_formatted'),
        (string) __('capell-admin::form.new_site_domain'),
        (string) __('capell-admin::setup.publish_site'),
        (string) __('capell-admin::setup.track_developer'),
        // Filament makes this one of the name of the record.
        'New ' . __('capell-admin::model_labels.page_url'),
        // The Layout Builder's own; its tests hold the name.
        'Change in visual editor',
    ];
    $buttons = firstPageGuideButtons($guide);

    expect($buttons)->toContain('Publish site', 'Change', 'Save', 'Publish', 'Save as draft')
        ->and(array_values(array_diff($buttons, $known)))->toBe([]);

    // The first task ends with the new headline in front of visitors.
    $task = str($guide)->between('### Change your home page in the visual editor', '### Publish, change a line')->toString();
    expect(firstPageGuideButtons($task))->toContain(SaveButtonEnum::Save->getLabel())
        ->and($task)->toContain('visitors see it at once');
});

it('names the button that is there in the last step of setup', function (): void {
    Queue::fake();
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    CreateDefaultLanguagesAction::run(['en']);
    $english = Language::query()->where('code', 'en')->firstOrFail();
    $theme = Theme::factory()->createOne(['key' => 'default', 'default' => true]);
    $site = Site::factory()->language($english)->withTranslations($english)->createOne(['theme_id' => $theme->getKey()]);
    CreateDefaultPagesAction::run($site->refresh(), $site->languages, ['home']);
    MarkFreshInstallSitesAction::run();
    test()->actingAsAdmin();

    expect(__('capell-admin::setup.try_it_edit_help'))->toContain(':save');

    Livewire::test(GuidedSetup::class)
        ->set('track', 'developer')
        ->call('createSamplePage')
        ->assertSet('created', true)
        ->assertSee(__('capell-admin::setup.try_it_edit_help', ['save' => SaveButtonEnum::Save->getLabel()]));
});
