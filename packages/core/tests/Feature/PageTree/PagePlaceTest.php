<?php

declare(strict_types=1);

use Capell\Core\Actions\PageTree\CheckPageTreeAction;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** @return list<int> page ids in the order people see them */
function pagesInOrder(): array
{
    return array_values(DB::table('pages')->orderBy('_lft')->pluck('id')->map(intval(...))->all());
}

it('gives a page saved without its events a place of its own', function (): void {
    $parent = Page::factory()->createOne();
    $page = Page::factory()->parent($parent)->makeOne();
    $page->saveQuietly();

    $moved = Page::factory()->site($parent->site)->createOne();
    $moved->parent_id = $page->id;
    $moved->saveQuietly();

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and($moved->fresh()->ancestors()->pluck('id')->all())->toEqualCanonicalizing([$parent->id, $page->id]);
});

it('keeps a page where it is when it is saved with the parent it already has', function (): void {
    $first = Page::factory()->createOne();
    Page::factory()->count(2)->create();
    $child = Page::factory()->parent($first)->createOne();
    Page::factory()->parent($first)->createOne();
    $order = pagesInOrder();

    foreach ([$first, $child] as $page) {
        $page = $page->fresh();
        $page->fill(['name' => 'Renamed', 'parent_id' => $page->parent_id]);
        $page->save();
    }

    expect(pagesInOrder())->toBe($order)
        ->and($child->fresh()->name)->toBe('Renamed')
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
});

it('gives back the room it made when a listener refuses the save', function (): void {
    $parent = Page::factory()->createOne();
    $before = DB::table('pages')->get(['id', '_lft', '_rgt'])->all();
    Page::creating(static fn (Page $page): ?bool => $page->name === 'Refused' ? false : null);
    $page = Page::factory()->parent($parent)->makeOne(['name' => 'Refused']);

    expect($page->save())->toBeFalse()
        ->and($page->exists)->toBeFalse()
        ->and(DB::table('pages')->get(['id', '_lft', '_rgt'])->all())->toEqual($before);
});

it('keeps what a listener wrote when it refuses to move a page', function (string $event): void {
    $from = Page::factory()->createOne();
    $page = Page::factory()->site($from->site)->createOne();
    Page::$event(static function (Page $saved) use ($page): ?bool {
        if (! $saved->exists || $saved->isNot($page)) {
            return null;
        }

        Page::factory()->site($page->site)->createOne(['name' => 'Written by the listener']);

        return false;
    });
    $page->refresh()->parent_id = $from->id;

    expect($page->save())->toBeFalse()
        ->and(Page::query()->where('name', 'Written by the listener')->count())->toBe(1)
        ->and(DB::table('pages')->where('id', $page->id)->value('parent_id'))->toBeNull()
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
})->with(['before the save' => 'saving', 'before the update' => 'updating']);

it('makes room for a page among pages that a scope hides', function (): void {
    $parent = Page::factory()->createOne();
    Page::factory()->parent($parent)->createOne(['name' => 'Hidden']);
    $last = Page::factory()->parent($parent)->createOne();
    $hiddenAtTheTop = Page::factory()->site($parent->site)->createOne(['name' => 'Hidden']);
    Page::addGlobalScope('hides', static fn (Builder $query): Builder => $query->where('name', '!=', 'Hidden'));

    Page::factory()->parent($parent)->createOne();
    expect(CheckPageTreeAction::run()->isSound())->toBeTrue();

    $last->refresh()->saveAsRoot();
    expect(CheckPageTreeAction::run()->isSound())->toBeTrue();

    $hiddenAtTheTop->parent_id = $last->id;
    $hiddenAtTheTop->save();

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue();
});

it('writes the parent it was given although somebody else moved the page first', function (): void {
    $first = Page::factory()->createOne();
    $second = Page::factory()->site($first->site)->createOne();
    $page = Page::factory()->parent($first)->createOne();
    $sibling = Page::factory()->parent($first)->createOne();
    [$asIRemember, $siblingAsIRemember] = [$page->fresh(), $sibling->fresh()];

    $page->refresh()->appendToNode($second->refresh())->save();
    $asIRemember->appendToNode($first->refresh())->save();

    expect($page->refresh()->parent_id)->toBe($first->id)
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();

    $sibling->refresh()->appendToNode($second->refresh())->save();
    $page->refresh()->insertBeforeNode($siblingAsIRemember);

    expect($page->refresh()->parent_id)->toBe($second->id)
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
});

it('leaves a page alone when its parent is taken away and given back before the save', function (): void {
    $parent = Page::factory()->createOne();
    $page = Page::factory()->parent($parent)->createOne()->refresh();
    $page->parent_id = $parent->id;

    expect($page->isDirty())->toBeFalse()
        ->and($page->depth)->toBe(1);
});

it('keeps the tree right through creating, moving, deleting, restoring and deleting for good', function (): void {
    $top = Page::factory()->createOne();
    $pages = Page::factory()->count(4)->parent($top)->create();
    $elsewhere = Page::factory()->site($top->site)->createOne();

    $pages[0]->refresh()->appendToNode($pages[1]->refresh())->save();
    $pages[1]->refresh()->appendToNode($elsewhere->refresh())->save();
    $pages[2]->refresh()->insertBeforeNode($pages[3]->refresh());
    $elsewhere->refresh()->delete();
    $pages[0]->refresh()->restore();
    $pages[3]->refresh()->saveAsRoot();
    $pages[1]->refresh()->forceDelete();

    expect(CheckPageTreeAction::run()->isSound())->toBeTrue()
        ->and(Page::withTrashed()->pluck('id')->all())->toEqualCanonicalizing([$top->id, $elsewhere->id, $pages[2]->id, $pages[3]->id]);
});

it('refuses to put a page beneath itself', function (): void {
    $page = Page::factory()->createOne();
    $child = Page::factory()->parent($page)->createOne();
    $page->refresh()->parent_id = $child->id;

    expect(static fn (): bool => $page->save())->toThrow(LogicException::class)
        ->and($page->fresh()->parent_id)->toBeNull()
        ->and(CheckPageTreeAction::run()->isSound())->toBeTrue();
});
