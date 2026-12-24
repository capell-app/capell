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
 * @implements Pageable<Model>
 */
final class ReviewableStory extends Model implements Blueprintable, Pageable, Publishable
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

    /** @return BelongsTo<Site, Model> */
    public function site(): BelongsTo
    {
        /** @var BelongsTo<Site, Model> $relation */
        $relation = $this->belongsTo(Site::class);

        return $relation;
    }

    /** @return BelongsTo<Layout, $this> */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(Layout::class);
    }

    /** @return MorphOne<Translation, Model> */
    public function translation(): MorphOne
    {
        /** @var MorphOne<Translation, Model> $relation */
        $relation = $this->morphOne(Translation::class, 'translatable');

        return $relation;
    }

    /** @return MorphOne<PageUrl, Model> */
    public function pageUrl(): MorphOne
    {
        /** @var MorphOne<PageUrl, Model> $relation */
        $relation = $this->morphOne(PageUrl::class, 'pageable');

        return $relation;
    }

    /** @return MorphMany<PageUrl, Model> */
    public function pageUrls(): MorphMany
    {
        /** @var MorphMany<PageUrl, Model> $relation */
        $relation = $this->morphMany(PageUrl::class, 'pageable');

        return $relation;
    }

    /** @return MorphMany<Page, Model> */
    public function canonicalPages(): MorphMany
    {
        /** @var MorphMany<Page, Model> $relation */
        $relation = $this->morphMany(Page::class, 'canonical_pageable', 'meta->canonical_pageable_type', 'meta->canonical_pageable_id');

        return $relation;
    }

    /** @return MorphTo<Model, Model> */
    public function canonicalPage(): MorphTo
    {
        /** @var MorphTo<Model, Model> $relation */
        $relation = $this->morphTo('canonical_pageable', 'meta->canonical_pageable_type', 'meta->canonical_pageable_id');

        return $relation;
    }

    /** @return array<string, string> */
    #[Override]
    protected function casts(): array
    {
        return ['meta' => 'array', 'visible_from' => 'datetime', 'visible_until' => 'datetime'];
    }
}
