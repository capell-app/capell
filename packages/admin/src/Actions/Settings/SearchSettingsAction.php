<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Settings;

use Capell\Admin\Data\Navigation\SettingsHubGroupData;
use Capell\Admin\Data\Settings\SettingsSearchResultData;
use Capell\Admin\Filament\Settings\AdvancedSettingsSection;
use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Finds settings on the Settings screen by label and help text: every visible field on
 * every tab, and every package settings screen the screen links to.
 */
final class SearchSettingsAction
{
    use AsFake;
    use AsObject;

    public const int LIMIT = 30;

    /**
     * @param  callable(string): string  $tabUrl  the address that opens a tab, given its key
     * @param  list<SettingsHubGroupData>  $hubGroups
     * @return list<SettingsSearchResultData>
     */
    public function handle(Schema $form, string $search, callable $tabUrl, array $hubGroups = []): array
    {
        if (trim($search) === '') {
            return [];
        }

        $results = [];

        foreach ($form->getComponents() as $component) {
            if (! $component instanceof Tabs) {
                continue;
            }

            foreach ($component->getChildSchema()?->getComponents() ?? [] as $tab) {
                if (! $tab instanceof Tab) {
                    continue;
                }

                $tabKey = (string) $tab->getKey(isAbsolute: false);
                $location = $this->text($tab->getLabel());

                foreach ($this->fields($tab, advanced: false) as [$field, $advanced]) {
                    $results[] = new SettingsSearchResultData(
                        key: $tabKey . '.' . $field->getStatePath(isAbsolute: false),
                        label: $this->text($field->getLabel()),
                        help: $this->helperText($field),
                        location: $location,
                        url: $tabUrl($tabKey) . '#' . $field->getId(),
                        advanced: $advanced,
                    );
                }
            }
        }

        foreach ($hubGroups as $group) {
            foreach ($group->entries as $entry) {
                $results[] = new SettingsSearchResultData(
                    key: $entry->url,
                    label: $entry->label,
                    help: $entry->description,
                    location: (string) $group->group->getLabel(),
                    url: $entry->url,
                );
            }
        }

        $matches = array_values(array_filter(
            $results,
            fn (SettingsSearchResultData $result): bool => $result->label !== '' && $result->entry()->matches($search),
        ));

        usort($matches, fn (SettingsSearchResultData $first, SettingsSearchResultData $second): int => $first->entry()->rank($search) <=> $second->entry()->rank($search));

        return array_slice($matches, 0, self::LIMIT);
    }

    /**
     * @return list<array{0: Field, 1: bool}>
     */
    private function fields(Component $component, bool $advanced): array
    {
        $fields = [];

        foreach ($component->getChildSchemas() as $schema) {
            foreach ($schema->getComponents(withActions: false) as $child) {
                if (! $child instanceof Component) {
                    continue;
                }

                $childAdvanced = $advanced || AdvancedSettingsSection::isAdvanced($child);

                if ($child instanceof Field) {
                    $fields[] = [$child, $childAdvanced];

                    continue;
                }

                array_push($fields, ...$this->fields($child, $childAdvanced));
            }
        }

        return $fields;
    }

    private function helperText(Field $field): ?string
    {
        $parts = [];

        foreach ($field->getChildSchema(Field::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [] as $component) {
            if ($component instanceof Text) {
                $parts[] = $this->text($component->getContent());
            }
        }

        $help = trim(implode(' ', $parts));

        return $help === '' ? null : $help;
    }

    private function text(mixed $value): string
    {
        if ($value instanceof Htmlable) {
            return trim(strip_tags($value->toHtml()));
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
