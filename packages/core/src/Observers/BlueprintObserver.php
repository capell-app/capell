<?php

declare(strict_types=1);

namespace Capell\Core\Observers;

use Capell\Core\Actions\CaptureBlueprintSchemaSnapshotAction;
use Capell\Core\Actions\GenerateUniqueKeyAction;
use Capell\Core\Actions\KeepPageBuiltFromBlocksAction;
use Capell\Core\Actions\ValidateStoredViewSelectorsAction;
use Capell\Core\Enums\CacheEnum;
use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Support\CapellCoreHelper;
use Capell\Core\Support\Json\JsonEquivalence;
use Illuminate\Support\Arr;

class BlueprintObserver
{
    public function saving(Blueprint $blueprint): void
    {
        ValidateStoredViewSelectorsAction::run($blueprint);
    }

    public function creating(Blueprint $blueprint): void
    {
        $key = $blueprint->getAttribute('key');

        if (! is_string($key) || $key === '') {
            $blueprint->key = GenerateUniqueKeyAction::run($blueprint);
        }

        if ($blueprint->key === 'default') {
            $blueprintType = $blueprint->getAttribute('type');
            $blueprintValue = is_object($blueprintType) && property_exists($blueprintType, 'name')
                ? $blueprintType->name
                : $blueprintType;

            $blueprint->default = Blueprint::query()->where('type', $blueprintValue)->default()->doesntExist();
        }
    }

    public function updating(Blueprint $blueprint): void
    {
        if (! $this->hasSchemaDefinitionChanges($blueprint)) {
            return;
        }

        CaptureBlueprintSchemaSnapshotAction::run($blueprint, 'blueprint_schema_update', [
            'changed' => array_values(array_intersect(
                ['admin', 'meta', 'type'],
                array_keys($blueprint->getDirty()),
            )),
        ]);
    }

    public function updated(Blueprint $blueprint): void
    {
        $before = $blueprint->getOriginal('meta');

        if (is_array($before)
            && ($before['content_structure'] ?? null) === ContentStructure::Blocks->value
            && $blueprint->content_structure !== ContentStructure::Blocks) {
            KeepPageBuiltFromBlocksAction::forPagesOf($blueprint);
        }
    }

    public function saved(Blueprint $blueprint): void
    {
        $admin = $blueprint->admin ?? [];

        if (array_key_exists('role_restrictions', $admin) && is_array($admin['role_restrictions'])) {
            $blueprint->syncRoleRestrictions(
                array_values(array_map(intval(...), $admin['role_restrictions'])),
            );

            unset($admin['role_restrictions']);

            $blueprint->forceFill(['admin' => $admin])->saveQuietly();
        }

        CapellCoreHelper::flushCache([
            CacheEnum::Type,
            CacheEnum::MissingDefaultTypes,
            CacheEnum::HasSiteType,
            CacheEnum::FirstPageByTypeForSite,
            CacheEnum::ModelDefaultExists,
            CacheEnum::RelationExists,
        ]);
    }

    public function deleted(Blueprint $blueprint): void
    {
        $this->saved($blueprint);
    }

    public function restored(Blueprint $blueprint): void
    {
        $this->saved($blueprint);
    }

    private function hasSchemaDefinitionChanges(Blueprint $blueprint): bool
    {
        if ($blueprint->isDirty('type')) {
            return true;
        }

        // MySQL sorts the keys of stored JSON, so a form that sends the same settings back sends them in another order.
        return array_any(
            ['admin', 'meta'],
            fn (string $column): bool => ! JsonEquivalence::equivalent(
                json_encode($this->schemaMetadata($blueprint->getOriginal($column)), JSON_THROW_ON_ERROR),
                json_encode($this->schemaMetadata($blueprint->getAttribute($column)), JSON_THROW_ON_ERROR),
            ),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function schemaMetadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        return Arr::except($metadata, ['role_restrictions']);
    }
}
