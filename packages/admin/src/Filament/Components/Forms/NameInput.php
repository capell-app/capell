<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Override;

class NameInput extends TextInput
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('capell-admin::form.name'))
            ->required()
            // A rule, not maxLength(): the browser would cut a pasted name short without a word.
            ->rules(['max:255'])
            ->hint(__('capell-admin::generic.internal'))
            ->autofocus(fn (string $operation): bool => in_array($operation, ['create', 'createOption', 'replicate'], true));
    }

    public function withTitleUpdater(): self
    {
        // A state watcher runs on every keystroke; seed the completed input.
        return $this->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
            if (blank($state)) {
                return;
            }

            $translations = $get('translations');
            if (! is_array($translations)) {
                return;
            }

            $key = array_key_first($translations);
            if ($key === null) {
                return;
            }

            $translation = $translations[$key];
            if (! is_array($translation)) {
                return;
            }

            if (filled($translation['title'] ?? null)) {
                return;
            }

            $set(sprintf('translations.%s.title', $key), $state);
        })->extraInputAttributes(['x-on:change' => <<<'JS'
            const seeded = [];
            if ($state?.trim()) {
                const translations = $get('translations') ?? {};
                const key = Object.keys(translations)[0];
                if (
                    key !== undefined
                    && !(translations[key].title ?? '').trim()
                ) {
                    $set('translations.' + key + '.title', $state);
                    seeded.push('translations.' + key + '.title');
                }
            }
        JS . self::selectSeededTitleJs()], merge: true);
    }

    /**
     * Selects a title this script has just filled when the person is moving into it, as Tab
     * already does. A click puts the cursor after the filled text instead, so what they typed
     * or pasted into a field they saw as empty was added to the name.
     */
    protected static function selectSeededTitleJs(): string
    {
        return <<<'JS'

            if (seeded.length) {
                const name = $state;
                const select = () => queueMicrotask(() => {
                    const field = document.activeElement;
                    const path = Array.from(field?.attributes ?? [])
                        .find((attribute) => attribute.name.startsWith('wire:model'))?.value;
                    if (field?.value === name && seeded.some((title) => path?.endsWith('.' + title))) {
                        field.select();
                    }
                });
                // Only the move out of the name counts: the next press or key ends it.
                const move = new AbortController();
                for (const next of ['pointerdown', 'keydown']) {
                    document.addEventListener(next, () => move.abort(), { capture: true, signal: move.signal });
                }
                // A move by keyboard ends with the focus. A press of the mouse places its cursor after that,
                // in Safari even after the click event, so select again once the click is over.
                document.addEventListener('focusin', () => {
                    select();
                    document.addEventListener('click', () => setTimeout(() => move.signal.aborted || select()), { once: true, signal: move.signal });
                }, { once: true, signal: move.signal });
            }
        JS;
    }
}
