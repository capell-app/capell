<?php

declare(strict_types=1);

use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\Cache\CapellCacheManager;
use Capell\Core\Support\Cache\StoredRecords;
use Capell\Core\Support\Cache\StoredRecordsCopy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    $this->folder = storage_path('framework/testing/stored-records-' . getmypid());
    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->folder],
        'cache.serializable_classes' => false,
        'capell.disable_cache' => false,
    ]);
    Cache::forgetDriver('file');
    $this->manager = resolve(CapellCacheManager::class);
    $this->manager->flushLocalCache();
    // What the next request, or another process, gets for the same key.
    $this->nextRequest = function (string $key): mixed {
        $this->manager->flushLocalCache();

        return $this->manager->rememberCache($key, static fn (): string => 'built again');
    };
});

afterEach(function (): void {
    File::deleteDirectory($this->folder);
    Cache::forgetDriver('file');
});

it('gives the next request the records with everything loaded on them, without a question of the database', function (): void {
    $language = Language::factory()->createOne();
    $site = Site::factory()->recycle($language)->withTranslations()->create();
    Page::factory()->site($site)->withTranslations($language, ['title' => 'Stored page'], slug: 'stored-page')->create();
    $load = static fn (): EloquentCollection => Site::query()->with(['siteDomains', 'translations.language', 'language', 'theme', 'pages.translations'])->get();

    $built = $this->manager->rememberCache('sites', $load);
    DB::enableQueryLog();
    DB::flushQueryLog();
    $reused = ($this->nextRequest)('sites');
    $asked = DB::getQueryLog();

    expect($asked)->toBe([])
        ->and($reused)->toBeInstanceOf(EloquentCollection::class)
        ->and($reused->toArray())->toEqual($built->toArray())
        ->and($reused->first())->toBeInstanceOf(Site::class)
        ->and($reused->first()->is($built->first()))->toBeTrue()
        ->and($reused->first()->isDirty())->toBeFalse()
        ->and($reused->first()->default)->toBe($built->first()->default)
        ->and($reused->first()->created_at->equalTo($built->first()->created_at))->toBeTrue()
        ->and($reused->first()->pages->first()->translations->first()->title)->toBe('Stored page');
});

it('keeps records that hold each other, once each, with unsaved values and hidden columns', function (): void {
    $site = Site::factory()->create();
    $page = Page::factory()->site($site)->create();
    $page->setRelation('site', $site);

    $site->setRelation('pages', new EloquentCollection([$page]));
    $page->name = 'Not saved yet';
    $page->makeHidden('uuid');

    $this->manager->setToCache('pair', ['site' => $site, 'page' => $page, 'none' => null, 'count' => 2]);

    $pair = ($this->nextRequest)('pair');

    expect($pair['page']->site)->toBe($pair['site'])
        ->and($pair['site']->pages->first())->toBe($pair['page'])
        ->and($pair['page']->name)->toBe('Not saved yet')
        ->and($pair['page']->getDirty())->toBe(['name' => 'Not saved yet'])
        ->and($pair['page']->getHidden())->toContain('uuid')
        ->and([$pair['none'], $pair['count']])->toBe([null, 2]);
});

it('keeps what links two records', function (string $class): void {
    $link = $class === MorphPivot::class ? new MorphPivot : new Pivot;
    $link->setTable('model_has_roles')->setPivotKeys('model_id', 'role_id');
    $link->setRawAttributes(['model_id' => 5, 'role_id' => 7, 'model_type' => 'page'], sync: true);

    if ($link instanceof MorphPivot) {
        $link->setMorphType('model_type')->setMorphClass('page');
    }

    $this->manager->setToCache('link', (new Role)->setRelation('pivot', $link));
    $reused = ($this->nextRequest)('link')->getRelation('pivot');

    expect($reused)->toBeInstanceOf($class)
        ->and($reused->getAttributes())->toBe($link->getAttributes())
        ->and([$reused->getTable(), $reused->getForeignKey(), $reused->getRelatedKey()])->toBe(['model_has_roles', 'model_id', 'role_id']);
})->with([Pivot::class, MorphPivot::class]);

it('keeps the plain types a query gave its columns', function (): void {
    $site = Site::factory()->create()->mergeCasts(['pages_count' => 'integer', 'last_seen' => 'datetime:Y-m-d'])->setAttribute('pages_count', '3');
    $this->manager->setToCache('counted', $site);

    $counted = ($this->nextRequest)('counted');

    expect($counted)->toBeInstanceOf(Site::class)->and($counted->pages_count)->toBe(3)->and($counted->hasCast('last_seen'))->toBeTrue();
});

it('keeps a page of records', function (): void {
    $sites = Site::factory()->count(3)->create();
    $this->manager->setToCache('listed', new LengthAwarePaginator($sites->take(2), 3, 2, 1, ['path' => '/sites', 'pageName' => 'part']));

    $listed = ($this->nextRequest)('listed');

    expect($listed)->toBeInstanceOf(LengthAwarePaginator::class)
        ->and($listed->getCollection()->modelKeys())->toBe($sites->take(2)->modelKeys())
        ->and([$listed->total(), $listed->perPage(), $listed->lastPage()])->toBe([3, 2, 2])
        ->and($listed->url(2))->toBe('/sites?part=2');
});

it('builds a copy an earlier release stored again, and serves it from then on', function (Closure $older): void {
    $site = Site::factory()->create();
    config()->set('cache.serializable_classes');
    $this->manager->setToCache('older', $older($site));
    config()->set('cache.serializable_classes', false);
    Cache::forgetDriver('file');
    $this->manager->flushLocalCache();

    $asked = 0;
    $build = static function () use ($site, &$asked): EloquentCollection {
        $asked++;

        return new EloquentCollection([$site]);
    };

    for ($request = 1; $request <= 3; $request++) {
        $sites = $this->manager->rememberCache('older', $build);
        expect($sites)->toBeInstanceOf(EloquentCollection::class)->and($sites->first()->is($site))->toBeTrue();
        $this->manager->flushLocalCache();
    }

    expect($asked)->toBe(1);
})->with([
    'a collection' => [static fn (Site $site): EloquentCollection => new EloquentCollection([$site])],
    'a list with a record in it' => [static fn (Site $site): array => ['site' => $site]],
]);

it('reads the same key as nothing in every other way of asking, when only unusable objects are there', function (): void {
    config()->set('cache.serializable_classes');
    $this->manager->setToCache('older', Site::factory()->create());
    config()->set('cache.serializable_classes', false);
    Cache::forgetDriver('file');
    $this->manager->flushLocalCache();

    expect($this->manager->getFromCache('older'))->toBeNull()
        ->and($this->manager->cacheExists('older'))->toBeFalse();
});

it('leaves a server that runs an earlier release an object it does not take for records', function (): void {
    $stored = unserialize(serialize(StoredRecords::pack(new EloquentCollection([Site::factory()->create()]))), ['allowed_classes' => false]);

    expect($stored::class)->toBe('__PHP_Incomplete_Class')
        ->and(StoredRecords::unpack($stored))->toBeInstanceOf(EloquentCollection::class);
});

it('makes nothing but records out of what is stored', function (array $records): void {
    expect(StoredRecords::unpack(new StoredRecordsCopy($records)))->toBeNull();
})->with([
    'another class as a record' => [['version' => 1, 'root' => ['model' => 0], 'models' => [['class' => SplFileObject::class, 'attributes' => []]]]],
    'another class as a cast' => [['version' => 1, 'root' => ['model' => 0], 'models' => [[
        'class' => Site::class, 'exists' => true, 'connection' => null, 'table' => 'sites', 'attributes' => ['name' => 'x'], 'original' => ['name' => 'x'],
        'casts' => ['name' => SplFileObject::class . ':php://memory'], 'preventsLazyLoading' => false, 'hidden' => [], 'visible' => [], 'appends' => [], 'relations' => [],
    ]]]],
    'another class as a list' => [['version' => 1, 'root' => ['collection' => ArrayObject::class, 'items' => []], 'models' => []]],
    'a missing record' => [['version' => 1, 'root' => ['model' => 4], 'models' => []]],
    'another form' => [['version' => 99, 'root' => 'x', 'models' => []]],
]);

it('stores values as they are where the store gives back objects, and values it cannot turn into rows', function (): void {
    $site = Site::factory()->create();
    $other = new ArrayObject([1]);

    expect(StoredRecords::pack($other))->toBe($other)
        ->and(StoredRecords::pack(['a' => 1]))->toBe(['a' => 1]);

    config()->set('cache.serializable_classes');

    expect(StoredRecords::pack($site))->toBe($site);
});
