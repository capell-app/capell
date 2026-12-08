<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\GetFlatComponentKeysAction;
use Capell\Core\Models\Language;
use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Arr;
use Illuminate\Support\Js;
use LogicException;
use Override;

/**
 * Per-language fields shown away from the translations repeater, such as the search fields in a
 * page's SEO tab. The fields are rendered once per translation and bound to that translation's own
 * state, so the repeater saves them with the rest of the translation, and only the language picked
 * in the repeater's language tabs is shown. Their values count towards each language's completion.
 *
 *     TranslatedFields::for('meta')->fields([TextInput::make('title'), Textarea::make('description')])
 */
class TranslatedFields extends Group
{
    private string $base = 'meta';

    private string $repeaterName = 'translations';

    /** @var array<Component>|Closure(): array<Component> */
    private array|Closure $fields = [];

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->schema(fn (): array => $this->perLanguageGroups());
        // One shared selection: this follows the language tab chosen in the content.
        $this->extraAttributes(fn (): array => ($repeater = $this->getRepeater()) instanceof TranslationsRepeater
            ? ['x-data' => '{ activeTab: $wire.$entangle(' . Js::from($repeater->getActiveTabStatePath()) . ') }']
            : []);
    }

    /** The translation attribute the fields belong to, such as meta, or '' for the translation's own columns. */
    public static function for(string $base = 'meta'): static
    {
        $static = static::make();
        $static->base = $base;

        return $static;
    }

    /** @param array<Component>|Closure(): array<Component> $fields */
    public function fields(array|Closure $fields): static
    {
        $this->fields = $fields;

        return $this;
    }

    /** The translations repeater whose language tabs these fields follow; translations by default. */
    public function forRepeater(string $name): static
    {
        $this->repeaterName = $name;

        return $this;
    }

    public function getRepeater(): ?TranslationsRepeater
    {
        $repeater = $this->getRootContainer()->getComponent(
            fn (Component $component): bool => $component instanceof TranslationsRepeater && $component->getName() === $this->repeaterName,
            withHidden: true,
        );

        return $repeater instanceof TranslationsRepeater ? $repeater : null;
    }

    public function getRepeaterName(): string
    {
        return $this->repeaterName;
    }

    /**
     * Each field's path inside one translation, such as meta.description, for the repeater to save.
     *
     * @return list<string>
     */
    public function itemStatePaths(): array
    {
        return array_keys(Arr::dot($this->completenessKeys()));
    }

    /**
     * The fields' keys nested as the translation stores them, for the completion percentage.
     *
     * @return array<string, true|array<string, mixed>>
     */
    public function completenessKeys(): array
    {
        $group = $this->getChildComponents()[0] ?? null;
        if (! $group instanceof Component) {
            return [];
        }

        $keys = GetFlatComponentKeysAction::run($group);
        foreach (array_reverse($this->base === '' ? [] : explode('.', $this->base)) as $segment) {
            $keys = [$segment => $keys];
        }

        /** @var array<string, true|array<string, mixed>> $keys */
        return $keys;
    }

    /** @return list<Component> */
    private function perLanguageGroups(): array
    {
        $repeater = $this->getRepeater();
        if (! $repeater instanceof TranslationsRepeater) {
            return [];
        }

        $containerPath = $this->getContainer()->getStatePath();
        $repeaterPath = $repeater->getStatePath();
        throw_if(
            filled($containerPath) && ! str_starts_with((string) $repeaterPath, $containerPath . '.'),
            LogicException::class,
            "TranslatedFields must sit where the translations repeater's state is reachable: not inside a container with its own state path.",
        );
        $relative = filled($containerPath) ? substr((string) $repeaterPath, strlen($containerPath) + 1) : $repeaterPath;

        $items = array_keys($repeater->getItems());
        $groups = [];
        foreach ($items as $index => $uuid) {
            $absolutePath = implode('.', array_filter([$repeaterPath, (string) $uuid, $this->base], filled(...)));
            $language = $repeater->languageForItem((string) $uuid);
            $fields = array_map(static fn (Component $field): Component => $field->getClone(), $this->evaluate($this->fields));

            $groups[] = Group::make([
                ...(count($items) > 1 && $language instanceof Language
                    ? [Text::make(__('capell-admin::form.translated_fields_language', ['language' => $language->name]))->color('gray')->columnSpanFull()]
                    : []),
                ...$fields,
            ])
                ->statePath(implode('.', array_filter([$relative, (string) $uuid, $this->base], filled(...))))
                // The repeater saves these with the translation; the page itself has no column for them.
                ->dehydrated(false)
                ->columns(2)
                // Shown for the language chosen in the content's tabs. A language with a field error stays
                // shown whichever tab is chosen, so the error is seen. Filament's client-side visibility
                // also takes hidden languages out of the grid, so they leave no gaps.
                ->visibleJs(fn (): ?string => $this->hasErrorsUnder($absolutePath) ? null : 'activeTab === ' . ($index + 1));
        }

        return $groups;
    }

    private function hasErrorsUnder(string $statePath): bool
    {
        foreach ($this->getLivewire()->getErrorBag()->keys() as $key) {
            if (str_starts_with((string) $key, $statePath . '.')) {
                return true;
            }
        }

        return false;
    }
}
