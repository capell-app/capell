<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Models;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Concerns\HasBlueprint;
use Capell\Core\Models\Concerns\HasMetaData;
use Capell\Core\Models\Concerns\HasMorphModelRelations;
use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Contracts\Blueprintable;
use Capell\Core\Models\Contracts\Publishable;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;

/**
 * A package's own page-like record: not a page, but published and reviewed like one.
 *
 * @implements Pageable<$this>
 */
class ReviewableStory extends Model implements Blueprintable, Pageable, Publishable
{
    use HasBlueprint;
    use HasMetaData;
    use HasMorphModelRelations;
    use HasPublishDates;
    use HasTranslations;
    use SoftDeletes;

    protected $table = 'reviewable_stories';

    protected $guarded = [];

    public static function defaultOrdering(): PageOrderEnum
    {
        return PageOrderEnum::Latest;
    }

    public static function hasPageHierarchy(): bool
    {
        return false;
    }

    public static function getDefaultType(?string $group): ?Blueprint
    {
        return null;
    }

    public function shouldLogVisit(): bool
    {
        return false;
    }

    public function getParentUrl(Language $language, bool $fullUrl = false): string
    {
        return '/';
    }

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Layout, $this> */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(Layout::class);
    }

    /** @return MorphOne<Translation, $this> */
    public function translation(): MorphOne
    {
        return $this->morphOne(Translation::class, 'translatable');
    }

    /** @return MorphOne<PageUrl, $this> */
    public function pageUrl(): MorphOne
    {
        return $this->morphOne(PageUrl::class, 'pageable');
    }

    /** @return MorphMany<PageUrl, $this> */
    public function pageUrls(): MorphMany
    {
        return $this->morphMany(PageUrl::class, 'pageable');
    }

    /** @return MorphMany<Page, $this> */
    public function canonicalPages(): MorphMany
    {
        return $this->morphMany(Page::class, 'canonical_pageable', 'meta->canonical_pageable_type', 'meta->canonical_pageable_id');
    }

    /** @return MorphTo<Model, $this> */
    public function canonicalPage(): MorphTo
    {
        return $this->morphTo('canonical_pageable', 'meta->canonical_pageable_type', 'meta->canonical_pageable_id');
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['meta' => 'array', 'visible_from' => 'datetime', 'visible_until' => 'datetime'];
    }
}
