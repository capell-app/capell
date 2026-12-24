<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms\Page;

use Capell\Admin\Filament\Components\Forms\NameInput as BaseNameInput;
use Capell\Admin\Support\Pages\AutomaticPageAddress;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Override;

class NameInput extends BaseNameInput
{
    #[Override]
    public function withTitleUpdater(): self
    {
        return $this->afterStateUpdated(function (Get $get, Set $set, ?string $state, string $operation): void {
            if (blank($state)) {
                return;
            }

            if (! in_array($operation, ['create', 'createOption', 'replicate'], true)) {
                return;
            }

            $translations = $get('translations');

            if (! is_array($translations)) {
                return;
            }

            // Once any language has a title, the page is being written there.
            if (array_any($translations, static fn (mixed $translation): bool => is_array($translation) && filled($translation['title'] ?? null))) {
                return;
            }

            $keys = array_keys($translations);
            $openTab = $get('activeTab');
            $key = $keys[(is_numeric($openTab) ? (int) $openTab : 1) - 1] ?? $keys[0] ?? null;
            $translation = $key === null ? null : $translations[$key];

            if (! is_array($translation)) {
                return;
            }

            // Deferred updates already contain the submitted public title.
            // The internal name is only an initial default for a blank title.
            $set(sprintf('translations.%s.title', $key), $state);

            $isChangedManually = (bool) ($translation['slug_auto_update_disabled'] ?? false)
                || (bool) ($translation['is_slug_changed_manually'] ?? false);
            if (! $isChangedManually && blank(data_get($translation, 'meta.slug'))) {
                $languageId = $translation['language_id'] ?? null;
                $set(sprintf('translations.%s.meta.slug', $key), AutomaticPageAddress::make([$state], is_numeric($languageId) ? (int) $languageId : null));
            }
        })
            // A state watcher runs on every keystroke; seed the completed input.
            ->extraInputAttributes(function (string $operation): array {
                if (! in_array($operation, ['create', 'createOption', 'replicate'], true)) {
                    return [];
                }

                return ['x-on:change' => <<<'JS'
                    const seeded = [];
                    if ($state?.trim()) {
                        const translations = $get('translations') ?? {};
                        const keys = Object.keys(translations);
                        const key = keys[($get('activeTab') ?? 1) - 1] ?? keys[0];
                        // Only the language being written: once any has a title, the page is written there.
                        if (
                            translations[key]
                            && !Object.values(translations).some((translation) => (translation?.title ?? '').trim())
                        ) {
                            $set(`translations.${key}.title`, $state);
                            seeded.push(`translations.${key}.title`);
                        }
                    }
                JS . self::selectSeededTitleJs()];
            }, merge: true);
    }
}
