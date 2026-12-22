<?php

declare(strict_types=1);

use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('capell-frontend.write_html_cache', false);
    Cache::flush();
    test()->actingAsAdmin();

    $language = Language::factory()->english()->createOne(['default' => true]);
    Site::factory()->language($language)->withTranslations(languages: $language, siteDomainData: [
        'default' => true, 'domain' => 'bakery.test', 'scheme' => 'http', 'path' => null,
    ])->createOne();
    Blueprint::factory()->page()->create(['meta' => ['content_structure' => 'html']]);
    Layout::factory()->default()->create();
    bakeryPage('Opening times', '/opening-times');
    bakeryPage('Contact', '/contact');
});

function bakeryPage(string $title, string $address): Page
{
    $page = Page::factory()->site(Site::query()->firstOrFail())->type(Blueprint::query()->latest('id')->firstOrFail())->layout(Layout::query()->latest('id')->firstOrFail())->withTranslations(
        languages: Language::query()->firstOrFail(),
        data: ['title' => $title, 'content' => '<p>Ask us</p>'],
        slug: $address,
    )->createOne(['name' => $title, 'visible_from' => now()->subDay()]);
    defer()->invoke();

    return $page;
}

/** @return array{Testable, string} The editor after the link box is sent, and the text box's path. */
function sendLinkBox(string $typed): array
{
    $page = Page::query()->where('name', 'Opening times')->firstOrFail();
    $path = 'translations.record-' . $page->translations()->firstOrFail()->getKey() . '.content';
    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->callAction(
        TestAction::make('link')->schemaComponent($path, schema: 'form')->arguments([
            'editorSelection' => ['type' => 'text', 'anchor' => 1, 'head' => 7],
        ]),
        ['url' => $typed],
    );

    return [$editor, 'data.' . $path];
}

it('publishes a link that works for each ordinary way of typing it', function (string $typed, string $published): void {
    [$editor, $path] = sendLinkBox($typed);
    $editor->assertHasNoFormErrors();

    // The browser puts the link on the selected words, as the box tells it to.
    $link = null;
    $editor->assertDispatched('run-rich-editor-commands', function (string $event, array $sent) use (&$link): bool {
        foreach ($sent['commands'] as $command) {
            $link = $command['name'] === 'setLink' ? $command['arguments'][0] : $link;
        }

        return $link !== null;
    });
    $text = data_get($editor->instance(), $path);
    $text['content'][0]['content'][0]['marks'] = [['type' => 'link', 'attrs' => $link]];
    $editor->set($path, $text)->call('save')->assertHasNoFormErrors();
    defer()->invoke();
    auth()->logout();

    $page = (string) $this->get('http://bakery.test/opening-times')->assertOk()->getContent();

    expect(preg_match('/<a\b[^>]*>Ask us<\/a>/', $page, $anchor))->toBe(1)
        ->and($anchor[0] ?? '')->toContain('href="' . $published . '"');
})->with([
    'an address on this site' => ['/contact', '/contact'],
    'a web address' => ['https://example.com', 'https://example.com'],
    'an email link' => ['mailto:shop@example.com', 'mailto:shop@example.com'],
    'a page name' => ['contact', '/contact'],
    'a web address without https' => ['www.example.com', 'https://www.example.com'],
    'a phone link' => ['tel:+441234567890', 'tel:+441234567890'],
    'an email address' => ['shop@example.com', 'mailto:shop@example.com'],
    'a phone number' => ['01234 567 890', 'tel:01234567890'],
]);

it('says what is wrong before a link that would not work is added', function (string $typed, string $message): void {
    [$editor] = sendLinkBox($typed);

    $editor->assertHasFormErrors(['url'])
        ->assertNotDispatched('run-rich-editor-commands');

    expect(implode(' ', $editor->errors()->all()))->toContain($message);
})->with([
    'no such page' => ['wedding cakes', 'No live page here is called “wedding cakes”.'],
    'a script' => ['javascript:alert(1)', 'This link would not work.'],
    'a website without https' => ['example.com', 'Add https:// to the start, like this: https://example.com'],
]);
