<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\QuickCreatePageAction;
use Capell\Admin\Data\Pages\QuickCreatePageData;
use Capell\Admin\Filament\Actions\Page\ReplicatePageAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Admin\Filament\Resources\Pages\Pages\CreatePage;
use Capell\Admin\Filament\Resources\Pages\Pages\EditPage;
use Capell\Core\Actions\SetupPageUrlsAction;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Support\Arr;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class)->group('page');

beforeEach(function (): void {
    test()->actingAsAdmin();

    $this->english = Language::factory()->createOne(['name' => 'English', 'default' => true]);
    $this->german = Language::factory()->createOne(['name' => 'German', 'default' => false]);
    $this->type = Blueprint::factory()->page()->default()->createOne();
    $this->site = Site::factory()->language($this->english)->withTranslations([$this->english, $this->german])->createOne(['default' => true]);
    Layout::factory()->site($this->site)->default()->createOne();
});

/** A new page, opened on the site's own language. */
function newPageForm(): Testable
{
    return openLanguage(Livewire::test(CreatePage::class)->assertSuccessful(), test()->english);
}

/** The state path of one language in the form. */
function languageRow(Testable $form, Language $language): string
{
    $key = array_find_key($form->get('data.translations'), fn (array $row): bool => (int) $row['language_id'] === $language->id);

    return sprintf('data.translations.%s', expectPresent($key));
}

function openLanguage(Testable $form, Language $language): Testable
{
    $languages = array_map(intval(...), array_column($form->get('data.translations'), 'language_id'));

    return $form->set('data.activeTab', array_search($language->id, $languages, true) + 1);
}

function newestPage(): Page
{
    return Page::query()->latest('id')->firstOrFail();
}

/** @return list<int> */
function addressedLanguages(Page $page): array
{
    return array_values(PageUrl::query()->where('pageable_id', $page->id)->where('pageable_type', $page->getMorphClass())
        ->orderBy('language_id')->pluck('language_id')->map(intval(...))->all());
}

describe('a language nobody wrote', function (): void {
    it('gets no translation and no public address', function (): void {
        $form = newPageForm();
        $form->set('data.name', 'About us')->call('create')->assertHasNoFormErrors();

        $page = newestPage();

        expect($page->translations()->pluck('title', 'language_id')->all())->toBe([$this->english->id => 'About us'])
            ->and(addressedLanguages($page))->toBe([$this->english->id]);
    });

    it('takes no name either when the open language is another one', function (): void {
        $form = newPageForm();
        openLanguage($form, $this->german)->set('data.name', 'Über uns')->call('create')->assertHasNoFormErrors();

        expect(newestPage()->translations()->pluck('title', 'language_id')->all())->toBe([$this->german->id => 'Über uns']);
    });

    it('is saved as soon as it has a title', function (): void {
        $form = newPageForm();
        $form->set('data.name', 'About us')
            ->set(languageRow($form, $this->english) . '.title', 'About us')
            ->set(languageRow($form, $this->german) . '.title', 'Wir')
            ->call('create')->assertHasNoFormErrors();

        expect(addressedLanguages(newestPage()))->toBe([$this->english->id, $this->german->id]);
    });

    it('never loses other words typed in it: they ask for a title', function (string $field, mixed $words): void {
        $form = newPageForm();
        $row = languageRow($form, $this->german);
        $form->set(languageRow($form, $this->english) . '.title', 'About us')->set(sprintf('%s.%s', $row, $field), $words)
            ->call('create')
            ->assertHasErrors([$row . '.title' => 'required']);

        expect(Page::query()->count())->toBe(0);
    })->with([
        'content' => ['content', '<p>Wir sind hier</p>'],
        'summary' => ['meta.summary', 'Wir'],
    ]);

    it('asks for one title when nothing is written at all', function (): void {
        $form = newPageForm();
        $other = languageRow($form, $this->german);
        $form->call('create')
            ->assertHasErrors([languageRow($form, $this->english) . '.title' => 'required'])
            ->assertHasNoErrors([$other . '.title', $other . '.meta.slug']);
    });

    it('still needs its title when the page type and site require the language', function (): void {
        $this->type->update(['admin' => ['require_translations' => true]]);
        $this->site->update(['admin' => ['require_translations' => [$this->german->code]]]);

        $form = newPageForm();
        $form->set(languageRow($form, $this->english) . '.title', 'About us')->call('create')
            ->assertHasErrors([languageRow($form, $this->german) . '.title' => 'required']);
    });

    it('does not stop a page under a parent that is not in it', function (): void {
        $parent = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();

        $form = newPageForm();
        $form->set('data.parent_id', $parent->id)->set('data.name', 'Team')
            ->call('create')->assertHasNoFormErrors();

        expect(newestPage()->parent_id)->toBe($parent->id);
    });

    it('stays as it is on a page already saved in it', function (): void {
        $page = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations([$this->english, $this->german])->createOne();
        SetupPageUrlsAction::run($page);

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->set('data.name', 'New name')->call('save')->assertHasNoFormErrors();

        expect(addressedLanguages($page))->toBe([$this->english->id, $this->german->id]);
    });

    it('is not added to a saved page while it is empty', function (): void {
        $page = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();
        SetupPageUrlsAction::run($page);
        $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
        $rows = $editor->get('data.translations');

        $editor->set('data.translations', [...$rows, 'new' => ['language_id' => $this->german->id, 'title' => '', 'content' => '', 'meta' => ['slug' => '']]])
            ->call('save')->assertHasNoFormErrors();

        expect($page->translations()->pluck('language_id')->all())->toBe([$this->english->id])
            ->and(addressedLanguages($page))->toBe([$this->english->id]);
    });
});

describe('text longer than the database keeps', function (): void {
    it('says so at the name and the title', function (): void {
        $form = newPageForm();
        $title = languageRow($form, $this->english) . '.title';
        $form->set('data.name', str_repeat('n', 256))->set($title, str_repeat('t', 256))->call('create')
            ->assertHasErrors(['data.name' => 'max', $title => 'max']);

        $form->set('data.name', str_repeat('n', 255))->set($title, str_repeat('t', 255))->call('create')->assertHasNoFormErrors();

        expect(strlen((string) PageUrl::query()->sole()->url))->toBeLessThanOrEqual(191);
    });

    it('says so at the address, counting the pages above it', function (): void {
        $parent = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();
        $parent->translations()->sole()->update(['meta' => ['slug' => str_repeat('p', 100)]]);

        $form = newPageForm();
        $row = languageRow($form, $this->english);
        $form->set('data.parent_id', $parent->id)->set($row . '.title', 'Child')->set($row . '.meta.slug', str_repeat('c', 90))
            ->call('create')
            ->assertHasErrors([$row . '.meta.slug' => trans_choice('capell-admin::form.page_address_too_long', 1, ['count' => 1])]);

        $form->set($row . '.meta.slug', str_repeat('c', 89))->call('create')->assertHasNoFormErrors();
    });

    it('says so at the address when a page beneath it would no longer fit', function (): void {
        $parent = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();
        $parent->translations()->sole()->update(['meta' => ['slug' => 'short']]);
        $child = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->parent($parent)->createOne();
        $child->translations()->sole()->update(['meta' => ['slug' => str_repeat('c', 180)]]);
        SetupPageUrlsAction::run($parent->refresh());

        $editor = Livewire::test(EditPage::class, ['record' => $parent->getRouteKey()]);
        $slug = languageRow($editor, $this->english) . '.meta.slug';

        $editor->set($slug, 'much-longer')->call('save')
            ->assertHasErrors([$slug => trans_choice('capell-admin::form.page_address_too_long', 2, ['count' => 2])]);
        $editor->set($slug, 'shrt')->call('save')->assertHasNoErrors([$slug]);
    });

    it('says so at the order', function (): void {
        $page = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();

        Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])
            ->set('data.order', 99999999999)->call('save')->assertHasErrors(['data.order' => 'max']);
    });
});

describe('an address nobody typed', function (): void {
    it('comes by itself from a title whose letters give none', function (string $title, ?string $name, string $address): void {
        $form = newPageForm();
        $row = languageRow($form, $this->english);

        if ($name !== null) {
            $form->set('data.name', $name);
        }

        $form->set($row . '.title', $title)->call('create')->assertHasNoFormErrors();

        expect(newestPage()->translations()->sole()->slug)->toBe($address);
    })->with([
        'numbered' => ['会社概要', null, 'page-1'],
        'from the name' => ['会社概要', 'Company profile', 'company-profile'],
        'only a picture' => ['🎉', null, 'page-1'],
        'spelled in Latin letters' => ['Привет', null, 'privet'],
    ]);

    it('takes the next free number', function (): void {
        foreach (['page-1', 'page-2'] as $address) {
            $form = newPageForm();
            $form->set(languageRow($form, $this->english) . '.title', '会社概要')->call('create')->assertHasNoFormErrors();

            expect(newestPage()->translations()->sole()->slug)->toBe($address);
        }
    });

    it('comes back when somebody clears it on a new page', function (): void {
        $form = newPageForm();
        $row = languageRow($form, $this->english);
        $form->set($row . '.title', '会社概要')->set($row . '.meta.slug', 'mine')->set($row . '.meta.slug', '')
            ->call('create')->assertHasNoFormErrors();

        expect(newestPage()->translations()->sole()->slug)->toBe('page-1');
    });

    it('goes with the title when that is emptied, so the language is not half written', function (): void {
        $form = newPageForm();
        $row = languageRow($form, $this->german);
        $form->set($row . '.title', 'Wir')->set($row . '.title', '')
            ->set(languageRow($form, $this->english) . '.title', 'About us')->call('create')->assertHasNoFormErrors();

        expect(addressedLanguages(newestPage()))->toBe([$this->english->id]);
    });

    it('goes with the title in a browser too, which sends the address along with the title', function (string $title, string $address): void {
        $form = newPageForm();
        $row = languageRow($form, $this->german);
        $form->set([$row . '.title' => $title, $row . '.meta.slug' => $address])
            ->assertSet($row . '.slug_auto_update_disabled', false)
            ->set([$row . '.title' => '', $row . '.meta.slug' => ''])
            ->set(languageRow($form, $this->english) . '.title', 'About us')->call('create')->assertHasNoFormErrors();

        expect(addressedLanguages(newestPage()))->toBe([$this->english->id]);
    })->with([['Wir', 'wir'], ['Über Größe', 'uber-gro-e']]);

    it('stays when somebody typed it', function (): void {
        $form = newPageForm();
        $row = languageRow($form, $this->german);
        $form->set($row . '.title', 'Wir')->set($row . '.meta.slug', 'ueber-uns')->set($row . '.title', 'Unser Team')
            ->assertSet($row . '.slug_auto_update_disabled', true)
            ->assertSet($row . '.meta.slug', 'ueber-uns');
    });

    it('is asked for on a saved page in the words of the screen', function (): void {
        $page = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne();
        $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);
        $slug = languageRow($editor, $this->english) . '.meta.slug';

        $editor->set($slug, '')->call('save')->assertHasErrors([$slug => 'required']);

        expect($editor->errors()->first($slug))->toContain('page address')->not->toContain('slug');
    });

    it('comes by itself in the short New page form', function (): void {
        $page = QuickCreatePageAction::run(new QuickCreatePageData(
            title: '会社概要',
            slug: null,
            siteId: $this->site->id,
            languageId: $this->english->id,
            blueprintId: $this->type->id,
            parentId: null,
            publish: false,
        ), PageResource::class);

        expect($page->translations()->sole()->slug)->toBe('page-1');
    });
});

it('leaves out of a copy a language nobody wrote', function (): void {
    $page = Page::factory()->site($this->site)->for($this->type, 'blueprint')->withTranslations($this->english)->createOne(['name' => 'About us']);

    $editor = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()])->mountAction(ReplicatePageAction::class);
    $path = 'mountedActions.0.data.translations';
    $rows = $editor->get($path);
    $editor->set($path, [...$rows, 'new-german' => [...array_map(static fn (): null => null, expectPresent(Arr::first($rows))), 'language_id' => $this->german->id, 'meta' => []]])
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $copy = newestPage();

    expect($copy->is($page))->toBeFalse()
        ->and($copy->translations()->pluck('language_id')->all())->toBe([$this->english->id])
        ->and(addressedLanguages($copy))->toBe([$this->english->id]);
});

it('does not take the blocks a new language starts with for words', function (): void {
    $this->type->update(['meta' => [...($this->type->meta ?? []), 'content_structure' => ContentStructure::Blocks->value]]);

    newPageForm()->set('data.name', 'About us')->call('create')->assertHasNoFormErrors();

    expect(newestPage()->content_structure)->toBe(ContentStructure::Blocks)
        ->and(addressedLanguages(newestPage()))->toBe([$this->english->id]);
});
