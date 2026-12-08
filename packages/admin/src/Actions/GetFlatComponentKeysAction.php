<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Filament\Forms\Components\Field;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Pass a repeater item's child schema so state-dependent closures evaluate against
 * the item record rather than the repeater's parent model.
 *
 * Keys follow the saved data's shape: a field inside a container with its own state path, such
 * as a group with ->statePath('meta'), and a dotted field name such as meta.alt are nested under
 * meta, so a translation's meta.title is never mistaken for its title column.
 *
 * @method static array<string, true|array<string, mixed>> run(Component|Schema $component)
 */
class GetFlatComponentKeysAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<string, true|array<string, mixed>>
     */
    public function handle(Component|Schema $component): array
    {
        if ($component instanceof Schema) {
            return $this->collectFieldKeys($component->getComponents(withActions: false));
        }

        return $this->getFieldKeys($component);
    }

    /**
     * @return array<string, true|array<string, mixed>>
     */
    private function getFieldKeys(Component $component): array
    {
        return $this->collectFieldKeys($component->getChildComponents());
    }

    /**
     * @param  array<mixed>  $children
     * @return array<string, true|array<string, mixed>>
     */
    private function collectFieldKeys(array $children): array
    {
        $result = [];
        foreach ($children as $child) {
            if (! $child instanceof Component) {
                continue;
            }

            if ($child instanceof Field) {
                if (! $child->isDehydrated()) {
                    continue;
                }

                $statePath = $child->getStatePath(false) ?? '';

                if ($statePath !== '') {
                    $result = $this->merge($result, $this->nestUnder($statePath, true));
                }
            } else {
                $subKeys = $this->getFieldKeys($child);
                $statePath = $child->getStatePath(false) ?? '';

                $result = $this->merge($result, $statePath === '' ? $subKeys : $this->nestUnder($statePath, $subKeys));
            }
        }

        return $result;
    }

    /**
     * @param  true|array<string, mixed>  $value
     * @return array<string, true|array<string, mixed>>
     */
    private function nestUnder(string $statePath, true|array $value): array
    {
        foreach (array_reverse(explode('.', $statePath)) as $segment) {
            $value = [$segment => $value];
        }

        /** @var array<string, true|array<string, mixed>> $value */
        return $value;
    }

    /**
     * A key already holding nested fields keeps them when a field of the same name is seen.
     *
     * @param  array<string, mixed>  $into
     * @param  array<string, mixed>  $from
     * @return array<string, true|array<string, mixed>>
     */
    private function merge(array $into, array $from): array
    {
        foreach ($from as $key => $value) {
            $existing = $into[$key] ?? null;
            $into[$key] = is_array($existing) && is_array($value)
                ? $this->merge($existing, $value)
                : (is_array($existing) ? $existing : $value);
        }

        /** @var array<string, true|array<string, mixed>> $into */
        return $into;
    }
}
