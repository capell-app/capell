<?php

declare(strict_types=1);

use Capell\Admin\Actions\Pages\ScopePagesNeedingAttentionAction;
use Capell\Admin\Enums\PageAttentionEnum;
use Capell\Core\Models\Page;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A page-like model with no page hierarchy (a blog Article is one) has no `parent` relation, so
 * the "Needs attention" tile on its list used to throw BadMethodCallException on `parent()`.
 */
it('skips the orphaned check for page-like models without a page hierarchy', function (): void {
    $flatModel = new class extends Model
    {
        /** @use HasFactory<Factory<static>> */
        use HasFactory;

        protected $table = 'pages';

        public static function hasPageHierarchy(): bool
        {
            return false;
        }
    };

    Page::factory()->create();

    $count = ScopePagesNeedingAttentionAction::run($flatModel->newQuery(), [PageAttentionEnum::Orphaned])->count();

    expect($count)->toBe(0);
});

it('still finds orphaned pages whose parent has gone', function (): void {
    $orphan = Page::factory()->create();
    Page::query()->whereKey($orphan->getKey())->update(['parent_id' => 999999]);

    $ids = ScopePagesNeedingAttentionAction::run(Page::query(), [PageAttentionEnum::Orphaned])->pluck('id')->all();

    expect($ids)->toContain($orphan->getKey());
});
