<?php

declare(strict_types=1);

namespace Capell\Core\Support\Cache;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use ReflectionClass;
use Throwable;
use UnexpectedValueException;

/**
 * Keeps records in a cache store that gives back no objects (`cache.serializable_classes`, false in a new
 * Laravel application). There a stored model or collection came back unusable, so every request built and
 * stored it again.
 *
 * Records are stored as rows and made into models again on the way out. Only models, collections and pages of
 * them are made. Values that hold any other object are stored as they are.
 */
final class StoredRecords
{
    private const int VERSION = 1;

    /** @var list<array<string, mixed>> */
    private array $models = [];

    /** @var array<int, int> The place of each model by its object id, so one used twice is stored once. */
    private array $places = [];

    /** @var list<Model> */
    private array $restored = [];

    private function __construct() {}

    /** The value to put into the store. */
    public static function pack(mixed $value): mixed
    {
        if (! self::storeRefusesObjects() || ! self::holdsObject($value)) {
            return $value;
        }

        $records = new self;

        try {
            $root = $records->packValue($value);
        } catch (UnexpectedValueException) {
            return $value;
        }

        return new StoredRecordsCopy(['version' => self::VERSION, 'root' => $root, 'models' => $records->models]);
    }

    /** The value to use, or null when what the store gave back cannot be used. */
    public static function unpack(mixed $stored): mixed
    {
        $copy = self::copyIn($stored);

        if ($copy === null) {
            return self::holdsUnusable($stored) ? null : $stored;
        }

        if (($copy['version'] ?? null) !== self::VERSION || ! is_array($copy['models'] ?? null) || ! array_key_exists('root', $copy)) {
            return null;
        }

        try {
            return (new self)->unpackAll(array_values($copy['models']), $copy['root']);
        } catch (Throwable) {
            // Damaged, or of a class that has changed since: built again, as if nothing was stored.
            return null;
        }
    }

    private static function storeRefusesObjects(): bool
    {
        $allowed = config('cache.serializable_classes');

        return $allowed !== null && $allowed !== true;
    }

    /** @return array<array-key, mixed>|null */
    private static function copyIn(mixed $stored): ?array
    {
        if ($stored instanceof StoredRecordsCopy) {
            return $stored->records;
        }

        if (! is_object($stored) || $stored::class !== '__PHP_Incomplete_Class') {
            return null;
        }

        $properties = (array) $stored;
        $records = $properties['records'] ?? null;

        return ($properties['__PHP_Incomplete_Class_Name'] ?? null) === StoredRecordsCopy::class && is_array($records) ? $records : null;
    }

    private static function holdsObject(mixed $value): bool
    {
        return is_object($value) || (is_array($value) && array_any($value, self::holdsObject(...)));
    }

    /** An object the store would not give back, at any depth of an array. */
    private static function holdsUnusable(mixed $value): bool
    {
        return (is_object($value) && $value::class === '__PHP_Incomplete_Class')
            || (is_array($value) && array_any($value, self::holdsUnusable(...)));
    }

    /** Whether reading an attribute with this cast would make an object of a class the cast names. */
    private function namesClass(mixed $cast): bool
    {
        $type = is_string($cast) ? explode(':', $cast, 2)[0] : null;

        // Laravel's own name for a date is also a class of PHP.
        return $type === null || ($type !== 'datetime' && class_exists($type));
    }

    private function packValue(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            is_array($value) => ['array' => array_map($this->packValue(...), $value)],
            $value instanceof Model => ['model' => $this->packModel($value)],
            $value instanceof Collection => ['collection' => $value::class, 'items' => array_map($this->packValue(...), $value->all())],
            $value instanceof LengthAwarePaginator && $value::class === LengthAwarePaginator::class => ['paginator' => [
                'items' => $this->packValue($value->getCollection()),
                'total' => $value->total(),
                'perPage' => $value->perPage(),
                'currentPage' => $value->currentPage(),
                'path' => $value->path(),
                'pageName' => $value->getPageName(),
            ]],
            default => throw new UnexpectedValueException('Only records can be stored as rows.'),
        };
    }

    private function packModel(Model $model): int
    {
        $id = spl_object_id($model);

        if (isset($this->places[$id])) {
            return $this->places[$id];
        }

        throw_if(new ReflectionClass($model)->isAnonymous(), UnexpectedValueException::class, 'A model without a name cannot be made again.');

        $place = $this->places[$id] = count($this->models);
        $this->models[$place] = [];
        $untouched = new $model;
        $attributes = $model->getAttributes();
        $casts = array_diff_assoc($model->getCasts(), $untouched->getCasts());

        throw_if(array_any($casts, $this->namesClass(...)), UnexpectedValueException::class, 'A cast added to one record can only name a plain type.');

        $record = [
            'class' => $model::class,
            'exists' => $model->exists,
            'connection' => $model->getConnectionName(),
            'table' => $model->getTable(),
            'attributes' => $attributes,
            'original' => $model->getRawOriginal(),
            'casts' => $casts,
            'preventsLazyLoading' => $model->preventsLazyLoading,
        ];

        foreach (['hidden' => $model->getHidden(), 'visible' => $model->getVisible(), 'appends' => $model->getAppends()] as $list => $names) {
            $record[$list] = $names;
        }

        if ($model instanceof Pivot) {
            $record['pivot'] = [$model->getForeignKey(), $model->getRelatedKey(), $model instanceof MorphPivot ? $model->getMorphType() : null];
        }

        throw_if(self::holdsObject($record), UnexpectedValueException::class, 'A row holds plain values only.');

        $record['relations'] = array_map($this->packValue(...), $model->getRelations());
        $this->models[$place] = $record;

        return $place;
    }

    /** @param  list<mixed>  $models */
    private function unpackAll(array $models, mixed $root): mixed
    {
        // Every model first and what connects them after, because two can hold each other.
        foreach ($models as $record) {
            $this->restored[] = $this->unpackModel(is_array($record) ? $record : []);
        }

        foreach ($models as $place => $record) {
            foreach (is_array($record['relations'] ?? null) ? $record['relations'] : [] as $name => $related) {
                $this->restored[$place]->setRelation((string) $name, $this->unpackValue($related));
            }
        }

        return $this->unpackValue($root);
    }

    private function unpackValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (is_int($value['model'] ?? null)) {
            return $this->restored[$value['model']] ?? throw new UnexpectedValueException('A stored model is missing.');
        }

        if (is_array($value['array'] ?? null)) {
            return array_map($this->unpackValue(...), $value['array']);
        }

        if (is_array($value['paginator'] ?? null)) {
            $page = $value['paginator'];

            return new LengthAwarePaginator($this->unpackValue($page['items']), $page['total'], $page['perPage'], $page['currentPage'], [
                'path' => $page['path'],
                'pageName' => $page['pageName'],
            ]);
        }

        $class = $value['collection'] ?? null;

        throw_unless(is_string($class) && is_a($class, Collection::class, true) && is_array($value['items'] ?? null), UnexpectedValueException::class, 'Only collections are made again.');

        return new $class(array_map($this->unpackValue(...), $value['items']));
    }

    /** @param  array<array-key, mixed>  $record */
    private function unpackModel(array $record): Model
    {
        $class = $record['class'] ?? null;

        throw_unless(is_string($class) && is_subclass_of($class, Model::class) && new ReflectionClass($class)->isInstantiable(), UnexpectedValueException::class, 'Only models are made again.');

        throw_if(array_any($record['casts'], $this->namesClass(...)), UnexpectedValueException::class, 'A cast added to one record can only name a plain type.');

        $model = new $class;
        $model->exists = (bool) $record['exists'];
        $model->preventsLazyLoading = (bool) $record['preventsLazyLoading'];
        $model->setConnection($record['connection'])
            ->setTable($record['table'])
            ->mergeCasts($record['casts'])
            ->setHidden($record['hidden'])
            ->setVisible($record['visible'])
            ->setAppends($record['appends']);

        // Not retrieved from the database, so no model event is sent: the loaders declare what they reuse.
        $model->setRawAttributes($record['original'], sync: true);

        if ($record['attributes'] !== $record['original']) {
            $model->setRawAttributes($record['attributes']);
        }

        if ($model instanceof Pivot) {
            [$foreignKey, $relatedKey, $morphType] = $record['pivot'];
            $model->setPivotKeys($foreignKey, $relatedKey);

            if ($model instanceof MorphPivot && is_string($morphType)) {
                $model->setMorphType($morphType)->setMorphClass((string) $model->getAttribute($morphType));
            }
        }

        if (Model::isAutomaticallyEagerLoadingRelationships()) {
            $model->withRelationshipAutoloading();
        }

        return $model;
    }
}
