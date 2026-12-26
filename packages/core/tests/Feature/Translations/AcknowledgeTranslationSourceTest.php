<?php

declare(strict_types=1);

use Capell\Core\Actions\Translations\AcknowledgeTranslationSourceAction;
use Capell\Core\Actions\Translations\FingerprintTranslationFieldsAction;
use Capell\Core\Actions\Translations\ResolveChangedSourceFieldsAction;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;

/** @return array{Translation, Translation} the source in the site's default language, and its translation */
function acknowledgedTranslations(): array
{
    // The installation's default language is English; this site is written in German first.
    $english = Language::factory()->english()->default()->createOne();
    $german = Language::factory()->createOne(['default' => false]);
    $page = Page::factory()->site(Site::factory()->language($german)->createOne())->createOne();
    $page->translations()->forceDelete();

    $source = Translation::factory()->translatable($page)->language($german)->createOne(['title' => 'Speisekarte', 'content' => null, 'meta' => null]);
    $translation = Translation::factory()->translatable($page)->language($english)->createOne(['title' => 'Menu', 'content' => null, 'meta' => null]);

    return [$source, $translation];
}

it('measures a translation against the default language of its site, not of the installation', function (): void {
    [$source, $translation] = acknowledgedTranslations();

    expect(ResolveChangedSourceFieldsAction::run($translation->refresh(), $source->refresh()))->toBe([])
        ->and($source->getAttribute('source_fingerprints'))->toBeNull();

    // With a row in both default languages, the site's one is the source of a third language.
    $french = Translation::factory()->translatable($source->translatable)->language(Language::factory()->createOne(['default' => false]))
        ->createOne(['title' => 'Carte', 'content' => null, 'meta' => null]);
    $source->update(['title' => 'Unsere Speisekarte']);

    expect(ResolveChangedSourceFieldsAction::run($translation->refresh(), $source->refresh()))->toBe(['title'])
        ->and(ResolveChangedSourceFieldsAction::run($french->refresh(), $source))->toBe(['title'])
        ->and(ResolveChangedSourceFieldsAction::run($french, $translation))->not->toBe([]);
});

it('closes a translation for the version of the source that was looked at, and leaves its words and dates alone', function (): void {
    [$source, $translation] = acknowledgedTranslations();
    $source->update(['title' => 'Unsere Speisekarte']);
    $savedAt = $translation->refresh()->getRawOriginal('updated_at');
    $this->travel(1)->hours();

    expect(AcknowledgeTranslationSourceAction::run($translation, AcknowledgeTranslationSourceAction::version($source->refresh())))->toBeTrue()
        ->and(ResolveChangedSourceFieldsAction::run($translation->refresh(), $source))->toBe([])
        ->and($translation->title)->toBe('Menu')
        ->and($translation->getRawOriginal('updated_at'))->toBe($savedAt);

    // It counted for that version only.
    $source->update(['title' => 'Speisekarte im Sommer']);

    expect(ResolveChangedSourceFieldsAction::run($translation->refresh(), $source->refresh()))->toBe(['title']);
});

it('keeps a translation open when the source changed between the look and the click', function (): void {
    [$source, $translation] = acknowledgedTranslations();
    $source->update(['title' => 'Unsere Speisekarte']);
    $seen = AcknowledgeTranslationSourceAction::version($source->refresh());
    $source->update(['title' => 'Speisekarte im Sommer']);

    expect(AcknowledgeTranslationSourceAction::run($translation->refresh(), $seen))->toBeFalse()
        ->and(ResolveChangedSourceFieldsAction::run($translation->refresh(), $source->refresh()))->toBe(['title']);
});

it('does not call a translation outdated because it was measured against another language before', function (): void {
    [$source, $english] = acknowledgedTranslations();
    $french = Translation::factory()->translatable($source->translatable)->language(Language::factory()->createOne(['default' => false]))
        ->createOne(['title' => 'Carte', 'content' => null, 'meta' => null]);

    // As an earlier version stored it: the fields of the installation's default language, without naming the language.
    Translation::query()->whereKey($french->getKey())->toBase()
        ->update(['source_fingerprints' => json_encode(FingerprintTranslationFieldsAction::run($english->refresh()), JSON_THROW_ON_ERROR)]);

    expect(ResolveChangedSourceFieldsAction::run($french->refresh(), $source->refresh()))->toBeNull()
        ->and(ResolveChangedSourceFieldsAction::run($french, $english))->toBe([]);

    // The site is written in French first from now on: what was remembered of the German text says nothing about that.
    $english->update(['title' => 'Our menu']);

    expect(ResolveChangedSourceFieldsAction::run($english->refresh(), $source))->toBe([])
        ->and(ResolveChangedSourceFieldsAction::run($english, $french))->toBeNull();
});
