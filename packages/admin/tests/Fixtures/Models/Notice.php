<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Models;

use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PageVariationData;
use Capell\Core\Enums\PageOrderEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Concerns\HasPublishDates;
use Capell\Core\Models\Concerns\HasTranslations;
use Capell\Core\Models\Contracts\Publishable;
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
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint as TableBlueprint;
use Illuminate\Support\Facades\Schema;
use Override;

/**
 * A second kind of page with its own table that does not extend Page, as packages for
 * articles and events add.
 *
 * @implements Pageable<$this>
 */
class Notice extends Model implements Pageable, Publishable
{
    use HasPublishDates;
    use HasTranslations;
    use SoftDeletes;

    protected $table = 'notices';

    protected $guarded = [];

    /** Creates the table and registers the kind, as installing its package would. */
    public static function install(): void
    {
        Schema::create('notices', function (TableBlueprint $table): void {
            $table->id();
            $table->string('name');
            $table->foreignId('site_id');
            $table->foreignId('layout_id')->index();
            $table->foreignId('blueprint_id');
            $table->dateTime('visible_from')->nullable();
            $table->dateTime('visible_until')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        CapellCore::registerPageVariation(new PageVariationData(name: 'notice', model: self::class));
    }

    /** Laravel keeps the names of models for the whole process, so later tests would still find this kind. */
    public static function uninstall(): void
    {
        Relation::morphMap(array_diff(Relation::morphMap(), [self::class]), merge: false);
    }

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
    public function shouldLogVisit(): bool
    {
        return false;
    }

    #[Override]
    public function getParentUrl(Language $language, bool $fullUrl = false): string
    {
        return '/';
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
        return $this->morphTo('canonical_pageable');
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

    /** @return BelongsTo<Blueprint, $this> */
    public function blueprint(): BelongsTo
    {
        return $this->belongsTo(Blueprint::class);
    }
}
