<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\CapellCoreHelper;

it('answers again which languages there are once one is saved, deleted or restored', function (): void {
    $language = Language::factory()->createOne(['code' => 'aa', 'default' => true]);
    $answers = static fn (): array => [CapellCoreHelper::hasDefaultLanguage(), CapellCoreHelper::getLanguageCodesByIds([$language->id])];

    expect($answers())->toBe([true, ['aa']]);

    $language->update(['code' => 'ab']);
    expect($answers())->toBe([true, ['ab']]);

    $language->delete();
    expect($answers())->toBe([false, []]);

    $language->restore();
    expect($answers())->toBe([true, ['ab']]);
});

it('invalidates the persisted locale list when a language changes', function (): void {
    $first = Language::factory()->createOne(['code' => 'aa', 'order' => 100]);

    expect(Language::getLanguageLocales())->toContain($first->code);

    resolve(CapellCacheManager::class)->flushLocalCache();

    $second = Language::factory()->createOne(['code' => 'ab', 'order' => 101]);

    resolve(CapellCacheManager::class)->flushLocalCache();

    expect(Language::getLanguageLocales())->toContain($first->code, $second->code);
});
