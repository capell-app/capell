<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Blueprints;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

final class SaveInlineBlueprintAction
{
    use AsFake;
    use AsObject;

    /** @param array<string, mixed> $data */
    public function handle(?Blueprint $blueprint, array $data): Blueprint
    {
        Gate::authorize($blueprint instanceof Blueprint ? 'update' : 'create', $blueprint ?? Blueprint::class);
        unset($data['creation_mode']);

        if (! $blueprint instanceof Blueprint) {
            if (auth()->user()?->can('manageRestrictions', Page::class) !== true) {
                unset($data['admin']['role_restrictions']);
            }

            return Blueprint::query()->create($data);
        }

        unset($data['name'], $data['key'], $data['type']);
        foreach (['admin', 'meta'] as $attribute) {
            $existing = is_array($blueprint->{$attribute}) ? $blueprint->{$attribute} : [];
            $submitted = is_array($data[$attribute] ?? null) ? $data[$attribute] : [];
            if ($submitted !== []) {
                $data[$attribute] = self::withStored($submitted, $existing);
            }
        }

        return UpdateBlueprintAction::run($blueprint, $data);
    }

    /**
     * What was submitted, with the stored keys it does not name. A list is taken as it was submitted, so that
     * a row a person removed stays removed.
     *
     * @param  array<array-key, mixed>  $submitted
     * @param  array<array-key, mixed>  $stored
     * @return array<array-key, mixed>
     */
    private static function withStored(array $submitted, array $stored): array
    {
        foreach ($stored as $key => $value) {
            if (! array_key_exists($key, $submitted)) {
                $submitted[$key] = $value;
            } elseif (is_array($value) && is_array($submitted[$key]) && ! array_is_list($value) && ! array_is_list($submitted[$key])) {
                $submitted[$key] = self::withStored($submitted[$key], $value);
            }
        }

        return $submitted;
    }
}
