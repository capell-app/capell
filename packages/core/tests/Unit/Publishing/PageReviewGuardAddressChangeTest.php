<?php

declare(strict_types=1);

use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Page;
use Capell\Core\Support\Publishing\PageReviewGuard;
use Capell\Core\Support\Publishing\PublishSentinel;
use Capell\Tests\Fixtures\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A stored record edited through the page editor that sits outside the page tree and has no
 * parent column, as an event does. Strict models (the test suite's default) throw when a stored
 * record's missing column is read.
 */
function storedRecordWithoutParentColumn(): Model&Publishable
{
    $record = new class extends Model implements Publishable
    {
        use HasFactory;
        use HasPublishDates;
        use SoftDeletes;

        protected $table = 'events';
    };

    $record->setRawAttributes(['id' => 7, 'visible_from' => null, 'visible_until' => null, 'deleted_at' => null], true);
    $record->exists = true;

    return $record;
}

function bindAddressReviewHandler(): void
{
    app()->instance(PageReviewGuard::HANDLER, new class
    {
        public function stageForReview(): bool
        {
            return true;
        }
    });
}

afterEach(function (): void {
    app()->forgetInstance(PageReviewGuard::HANDLER);
});

it('saves a record without a parent column through the editor address check', function (): void {
    $record = storedRecordWithoutParentColumn();

    expect(PageReviewGuard::formChangesAddress($record, ['name' => 'Summer fair', 'parent_id' => null]))->toBeFalse();
});

it('judges a version restore of a record without a parent column by its dates alone', function (): void {
    bindAddressReviewHandler();
    $record = storedRecordWithoutParentColumn();
    $draft = CarbonImmutable::now()->addYears(PublishSentinel::DRAFT_BOUNDARY_YEARS + 1)->toDateTimeString();

    // Visitors see it now, so putting it back to a draft would take it off the site.
    expect(PageReviewGuard::restoreNeedsReview(new User, $record, ['attributes' => ['visible_from' => $draft]]))->toBeTrue();

    $record->setRawAttributes([...$record->getAttributes(), 'visible_from' => $draft], true);

    expect(PageReviewGuard::restoreNeedsReview(new User, $record, ['attributes' => ['visible_from' => $draft]]))->toBeFalse()
        ->and(PageReviewGuard::restoreNeedsReview(new User, $record, ['attributes' => ['visible_from' => null]]))->toBeTrue();
});

it('still treats a new parent as an address change for a page in the tree', function (): void {
    $page = new Page;
    $page->setRawAttributes(['id' => 3, 'parent_id' => 5], true);
    $page->exists = true;

    expect(PageReviewGuard::formChangesAddress($page, ['parent_id' => 6]))->toBeTrue()
        ->and(PageReviewGuard::formChangesAddress($page, ['parent_id' => 5, 'translations' => []]))->toBeFalse();
});
