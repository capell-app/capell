<?php

declare(strict_types=1);

namespace Capell\Admin\Filament\Components\Forms;

use Capell\Admin\Actions\GetFlatComponentKeysAction;
use Capell\Admin\Support\Filament\RenderedStateBindings;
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
 *
 * Pass a closure returning the fields when a field's own closures use \$this (such as a View whose
 * view data reads its record): it is called once per language, where an array is cloned.
 */
class TranslatedFields extends Group
{
    /** The page form's translations repeater, whose language tabs these fields follow. */
    private const string REPEATER_NAME = 'translations';

    private string $base = 'meta';

    /** @var array<Component>|Closure(): array<Component> */
    private array|Closure $fields = [];

    private ?TranslationsRepeater $shownRepeater = null;

    /** @var list<array-key> The languages the fields were last built for, by their key in the repeater's state. */
    private array $shownItems = [];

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

    #[Override]
    public function toHtml(): string
    {
        foreach ($this->getChildSchemas() as $schema) {
            RenderedStateBindings::complete($schema);
        }

        return parent::toHtml();
    }

    public function getRepeater(): ?TranslationsRepeater
    {
        $repeater = $this->getRootContainer()->getComponent(
            fn (Component $component): bool => $component instanceof TranslationsRepeater && $component->getName() === self::REPEATER_NAME,
            withHidden: true,
        );

        return $repeater instanceof TranslationsRepeater ? $repeater : null;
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

    /**
     * The first save of a new language gives it another key. Fields that still had the old one would put a language
     * without a name back in the form, and the next save would be refused because of it.
     */
    #[Override]
    protected function areCachedDefaultChildSchemasFresh(): bool
    {
        return ! $this->shownRepeater instanceof TranslationsRepeater
            || $this->shownItems === $this->itemKeys($this->shownRepeater);
    }

    /** @return list<array-key> */
    private function itemKeys(TranslationsRepeater $repeater): array
    {
        $state = $repeater->getRawState();

        return is_array($state) ? array_keys($state) : [];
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
        $this->shownRepeater = $repeater;
        $this->shownItems = $this->itemKeys($repeater);
        $groups = [];
        foreach ($items as $index => $uuid) {
            $absolutePath = implode('.', array_filter([$repeaterPath, (string) $uuid, $this->base], filled(...)));
            $language = $repeater->languageForItem((string) $uuid);
            $fields = $this->fieldsForOneLanguage();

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

    /**
     * A closure is called once per language, so each language gets its own component instances;
     * that suits components whose own closures refer to \$this. An array is cloned per language.
     *
     * @return array<Component>
     */
    private function fieldsForOneLanguage(): array
    {
        if ($this->fields instanceof Closure) {
            /** @var array<Component> $fields */
            $fields = $this->evaluate($this->fields);

            return $fields;
        }

        return array_map(static fn (Component $field): Component => $field->getClone(), $this->fields);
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
