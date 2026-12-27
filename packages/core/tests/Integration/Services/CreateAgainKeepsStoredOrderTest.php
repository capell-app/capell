<?php

declare(strict_types=1);

use Capell\Core\Actions\CreateThemeAction;
use Capell\Core\Contracts\ModelInterceptors\LayoutInterceptorInterface;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Models\Theme;
use Capell\Core\Support\Creator\BlueprintCreator;
use Capell\Core\Support\Creator\LayoutCreator;
use Capell\Core\Support\Creator\PageCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** The keys of every object the other way round. The order of a list is its own and stays. */
function withKeysReversed(mixed $value): mixed
{
    if (! is_array($value)) {
        return $value;
    }

    $value = array_map(withKeysReversed(...), $value);

    return array_is_list($value) ? $value : array_reverse($value, true);
}

/**
 * Stores the settings of every record with their keys in another order, as MySQL does by itself.
 *
 * @param  class-string<Model>  $model
 */
function storeSettingsInAnotherOrder(string $model): void
{
    $table = (new $model)->getTable();

    foreach (DB::table($table)->get(['id', 'admin', 'meta']) as $row) {
        DB::table($table)->where('id', $row->id)->update(array_map(
            static fn (?string $json): ?string => $json === null
                ? null
                : json_encode(withKeysReversed(json_decode($json, true, flags: JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR),
            ['admin' => $row->admin, 'meta' => $row->meta],
        ));
    }
}

/**
 * @param  class-string<Model>  $model
 * @return list<array<string, mixed>>
 */
function storedRows(string $model): array
{
    return array_values(DB::table((new $model)->getTable())->orderBy('id')->get()
        ->map(static fn (stdClass $row): array => (array) $row)->all());
}

it('saves nothing when the same record is made again and only the order of its stored settings differs', function (string $model, Closure $create): void {
    $create();
    storeSettingsInAnotherOrder($model);
    $before = storedRows($model);
    $this->travel(1)->hours();

    $create();

    expect($before)->not->toBeEmpty()
        ->and(storedRows($model))->toBe($before);
})->with([
    'layouts' => [Layout::class, fn () => resolve(LayoutCreator::class)->setup()],
    'blueprints' => [Blueprint::class, fn () => resolve(BlueprintCreator::class)->createPageTypes()],
    'theme' => [Theme::class, fn (): Theme => CreateThemeAction::run()],
    'error page' => [Page::class, function (): void {
        $site = Site::query()->first() ?? Site::factory()->withTranslations()->createOne();
        $page = resolve(PageCreator::class)->createErrorPage($site);

        if ($page->wasRecentlyCreated) {
            $page->update(['meta' => [...(array) $page->meta, 'note' => 'Ours']]);
        }
    }],
]);

it('still saves a changed setting, and a list in another order', function (array $meta): void {
    $layout = Layout::factory()->createOne(['key' => 'own', 'meta' => ['columns' => 2, 'areas' => ['top', 'side']]]);

    CapellCore::createOrUpdateModel(Layout::class, 'own', static fn (): array => ['meta' => $meta], LayoutInterceptorInterface::class);

    expect($layout->refresh()->meta)->toEqual($meta);
})->with([
    'another value' => [['areas' => ['top', 'side'], 'columns' => 3]],
    'a text instead of a number' => [['areas' => ['top', 'side'], 'columns' => 'two']],
    'a list in another order' => [['areas' => ['side', 'top'], 'columns' => 2]],
    'a setting less' => [['columns' => 2]],
]);
