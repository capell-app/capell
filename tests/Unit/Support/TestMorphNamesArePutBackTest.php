<?php

declare(strict_types=1);

use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Relations\Relation;

it('adds a model name', function (): void {
    Relation::morphMap(['left-behind' => Page::class]);

    expect(Relation::morphMap())->toHaveKey('left-behind');
});

it('no longer finds the model name an earlier test added', function (): void {
    expect(Relation::morphMap())->not->toHaveKey('left-behind');
})->depends('it adds a model name');
