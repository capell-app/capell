<?php

declare(strict_types=1);

use Capell\Admin\Actions\ScopePageRestoreVisibilityAction;
use Capell\Admin\Tests\Fixtures\Models\ReviewableStory;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

uses(CreatesAdminUser::class);

/** A package's own page-like record, such as an article, goes through the same admin screens as a page. */
it('keeps live records open when one is deleted, and hides a deleted one from a person who may not see it', function (): void {
    Schema::create('reviewable_stories', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        foreach (['site_id', 'blueprint_id'] as $column) {
            $table->unsignedBigInteger($column)->nullable();
        }

        $table->softDeletes();
        $table->timestamps();
    });
    Gate::policy(ReviewableStory::class, (new class
    {
        public function view(User $user, ReviewableStory $story): bool
        {
            return $story->name !== 'Not for this person';
        }
    })::class);
    test()->actingAsUser();

    foreach (['Live', 'Deleted', 'Not for this person'] as $name) {
        (new ReviewableStory)->forceFill(['name' => $name, 'deleted_at' => $name === 'Live' ? null : now()])->saveQuietly();
    }

    $stories = ReviewableStory::query()->withoutGlobalScope(SoftDeletingScope::class);

    expect(ScopePageRestoreVisibilityAction::run($stories)->pluck('name')->all())->toBe(['Live', 'Deleted']);
});
