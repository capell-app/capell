<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;

beforeEach(function (): void {
    $this->english = Language::factory()->english()->createOne();
    $this->french = Language::factory()->french()->createOne();
    $this->site = Site::factory()->language($this->english)->withTranslations([$this->english, $this->french])->createOne();
    $this->home = Page::factory()->site($this->site)->home()->withTranslations($this->english, ['title' => 'Welcome'], slug: '/')->published()->createOne(['meta' => null]);
});

it('puts a new translation of the home page at the start of its language', function (): void {
    $translation = $this->home->translations()->create(['language_id' => $this->french->id, 'title' => 'Bienvenue']);

    expect($translation->slug)->toBe('/')
        ->and($this->home->pageUrls()->where('language_id', $this->french->id)->value('url'))->toBe('/');
});

it('keeps an address that was typed', function (): void {
    $translation = $this->home->translations()->create(['language_id' => $this->french->id, 'title' => 'Bienvenue', 'meta' => ['slug' => 'accueil']]);

    expect($translation->slug)->toBe('accueil');
});

it('makes the address from the title for any other page, and when the place is taken', function (): void {
    $about = Page::factory()->site($this->site)->withTranslations($this->english, ['title' => 'About'], slug: 'about')->createOne(['meta' => null]);
    $other = Page::factory()->site($this->site)->withTranslations($this->english, ['title' => 'News'], slug: 'news')->createOne(['meta' => null]);
    Translation::withoutEvents(fn (): Translation => $other->translations()->create(['language_id' => $this->french->id, 'title' => 'Accueil', 'meta' => ['slug' => '/']]));

    expect($about->translations()->create(['language_id' => $this->french->id, 'title' => 'À propos'])->slug)->toBe('a-propos')
        ->and($this->home->translations()->create(['language_id' => $this->french->id, 'title' => 'Bienvenue'])->slug)->toBe('bienvenue');
});
