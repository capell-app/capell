<?php

declare(strict_types=1);

namespace Capell\Admin\Actions;

use Capell\Admin\Data\PageRestoreResultData;
use Capell\Admin\Support\Bin\RestoredAddressWords;
use Capell\Admin\Support\Pages\DeletedPageTypes;
use Capell\Core\Actions\CollectPageRestoreCascadeIdsAction;
use Capell\Core\Actions\RestorePageTypesAction;
use Capell\Core\Exceptions\PageRestoreCancelledException;
use Capell\Core\Models\Page;
use Capell\Core\Support\PageTree\PageTreeLock;
use Capell\Core\Support\Permissions\SiteAccess;
use Capell\Core\Support\Url\FreeAddressesForRestore;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Authorise the entire recorded restore cascade under lock before restoring any page. */
final class RestorePageCascadeAction
{
    use AsFake;
    use AsObject;

    public function handle(Page $page): bool
    {
        return $this->restoreWithResult($page)->restored;
    }

    /** @param  bool  $atFreeAddress  a page whose address another page has taken comes back at a free one */
    public function restoreWithResult(Page $page, bool $atFreeAddress = false): PageRestoreResultData
    {
        // Re-read all candidates on each attempt: overlapping ancestor locks can deadlock.
        try {
            return $page->getConnection()->transaction(fn (): PageRestoreResultData => PageTreeLock::run($page->getConnection(), function () use ($page, $atFreeAddress): PageRestoreResultData {
                $locked = SiteAccess::current()->query($page::class)->onlyTrashed()->whereKey($page->getKey())->lockForUpdate()->first();
                if (! $locked instanceof Page) {
                    return new PageRestoreResultData(false);
                }

                Gate::authorize('restore', $locked);

                $deletedTypes = DeletedPageTypes::of($locked, CollectPageRestoreCascadeIdsAction::run($locked, lockForUpdate: true));
                if (! $deletedTypes->mayComeBack()) {
                    return new PageRestoreResultData(false, refusal: $deletedTypes->refusal());
                }

                RestorePageTypesAction::run($deletedTypes->ids());
                $locked->unsetRelation('blueprint');

                if (! CanRestorePageCascadeAction::run($locked, lockForUpdate: true)) {
                    throw PageRestoreCancelledException::membersNotRestorable();
                }

                $ids = CollectPageRestoreCascadeIdsAction::run($locked, lockForUpdate: true);
                $notice = BuildPageRestoreNoticeAction::run($locked, $ids);

                $addresses = $atFreeAddress ? FreeAddressesForRestore::plan($locked, $ids) : null;
                $addresses?->apply();

                if (! $locked->restore()) {
                    throw PageRestoreCancelledException::membersNotRestorable();
                }

                return new PageRestoreResultData(true, implode(' ', array_filter([$notice, e($deletedTypes->cameBack()), $addresses instanceof FreeAddressesForRestore ? e(RestoredAddressWords::after($addresses)) : null])) ?: null, newAddress: $addresses?->newAddressOf($locked));
            }), attempts: 3);
        } catch (PageRestoreCancelledException) {
            return new PageRestoreResultData(false);
        }
    }
}
