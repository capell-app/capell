<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Models;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Concerns\HasBlueprint;
use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Contracts\Translatable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;

/**
 * A package's page that has no parent or children and does not extend Page, as an event is.
 * It reads the pages table and its addresses and translations, so a test can make one with the Page factory.
 *
 * @implements Pageable<$this>
 */
class FlatPage extends Model implements Blueprintable, Pageable, Publishable, Translatable
{
    use HasBlueprint;
    use HasPublishDates;
    use HasTranslations;
    use SoftDeletes;

    protected $table = 'pages';

    #[Override]
    public static function defaultOrdering(): PageOrderEnum
    {
        return PageOrderEnum::Latest;
    }

    #[Override]
    public static function hasPageHierarchy(): bool
    {
        return false;
    }

    #[Override]
    public static function getDefaultType(?string $group): ?Blueprint
    {
        return null;
    }

    #[Override]
    public function getMorphClass(): string
    {
        return 'page';
    }

    #[Override]
    public function shouldLogVisit(): bool
    {
        return false;
    }

    #[Override]
    public function getParentUrl(Language $language, bool $fullUrl = false): string
    {
        return '';
    }

    /** @return BelongsTo<Site, $this> */
    #[Override]
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Layout, $this> */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(Layout::class);
    }

    /** @return MorphOne<PageUrl, $this> */
    #[Override]
    public function pageUrl(): MorphOne
    {
        return $this->morphOne(PageUrl::class, 'pageable');
    }

    /** @return MorphMany<PageUrl, $this> */
    #[Override]
    public function pageUrls(): MorphMany
    {
        return $this->morphMany(PageUrl::class, 'pageable');
    }

    /** @return MorphMany<Page, $this> */
    #[Override]
    public function canonicalPages(): MorphMany
    {
        return $this->morphMany(Page::class, 'canonical_pageable', 'meta->canonical_pageable_type', 'meta->canonical_pageable_id');
    }

    /** @return MorphTo<Model, $this> */
    #[Override]
    public function canonicalPage(): MorphTo
    {
        return $this->morphTo(type: 'meta->canonical_pageable_type', id: 'meta->canonical_pageable_id');
    }
}
