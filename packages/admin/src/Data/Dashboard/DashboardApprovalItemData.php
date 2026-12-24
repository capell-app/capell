<?php

declare(strict_types=1);

namespace Capell\Admin\Data\Dashboard;

use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

final class DashboardApprovalItemData extends Data
{
    /** @param  class-string<Model>|null  $recordType  what kind of record `pageId` is the key of, where it is not a workspace's page */
    public function __construct(
        public readonly int $pageId,
        public readonly int $siteId,
        public readonly string $siteName,
        public readonly string $title,
        public readonly string $submitter,
        public readonly ?string $submittedAt,
        public readonly ?string $deadline,
        public readonly string $reviewUrl,
        public readonly ?string $timezone = null,
        public readonly ?string $recordType = null,
    ) {}
}
