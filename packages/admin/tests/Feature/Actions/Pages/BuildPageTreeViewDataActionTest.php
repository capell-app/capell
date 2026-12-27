<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\BuildPageTreeViewDataAction;
use Capell\Admin\Filament\Resources\Pages\PageResource;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;

uses(CreatesAdminUser::class);

it('builds page tree data with ordered ancestors and related branches', function (): void {
    test()->actingAsAdmin();
    $site = Site::factory()->withTranslations()->create();
    $home = Page::factory()->recycle($site)->home()->published()->withTranslations()->create();
    $root = Page::factory()->recycle($site)->withTranslations()->create();
    $ancestor = Page::factory()->recycle($site)->parent($root)->withTranslations()->create();
    $record = Page::factory()->recycle($site)->parent($ancestor)->withTranslations()->create();
    $sibling = Page::factory()->recycle($site)->parent($ancestor)->withTranslations()->create();
    $child = Page::factory()->recycle($site)->parent($record)->withTranslations()->create();

    $data = BuildPageTreeViewDataAction::run($record->refresh());

    expect($data['record']->is($record))->toBeTrue()
        ->and($data['home']?->getKey())->toBe($home->getKey())
        ->and($data['ancestors']->pluck('id')->all())->toBe([$root->getKey(), $ancestor->getKey()])
        ->and($data['siblings']->pluck('id')->all())->toEqualCanonicalizing([$record->getKey(), $sibling->getKey()])
        ->and($data['children']->pluck('id')->all())->toBe([$child->getKey()])
        ->and($data['resourceClass'])->toBe(PageResource::class)
        ->and($data['resourceIcon'])->not->toBeNull();
});

it('returns empty ancestor data when the record is a root without a home page', function (): void {
    $site = Site::factory()->withTranslations()->create();
    $record = Page::factory()->recycle($site)->withTranslations()->create();

    $data = BuildPageTreeViewDataAction::run($record);

    expect($data['home'])->toBeNull()
        ->and($data['ancestors'])->toBeEmpty()
        ->and($data['children'])->toBeEmpty();
});
