<?php

declare(strict_types=1);

namespace Capell\Core\Models;

use Capell\Core\Actions\Redirects\DismissRedirectSuggestionAction;
use Capell\Core\Actions\Redirects\ListRedirectSuggestionsAction;
use Capell\Core\Concerns\HasCapellTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A missing address an editor chose not to redirect. Written by
 * {@see DismissRedirectSuggestionAction}; {@see ListRedirectSuggestionsAction} leaves it out.
 *
 * @property int $id
 * @property int $site_id
 * @property int $language_id
 * @property string $url
 * @property int|null $dismissed_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Site $site
 * @property-read Language $language
 *
 * @method static Builder<static>|RedirectSuggestionDismissal newModelQuery()
 * @method static Builder<static>|RedirectSuggestionDismissal newQuery()
 * @method static Builder<static>|RedirectSuggestionDismissal query()
 */
final class RedirectSuggestionDismissal extends Model
{
    use HasCapellTable;

    /** @use HasFactory<Factory<self>> */
    use HasFactory;

    protected $table = 'redirect_suggestion_dismissals';

    protected $fillable = [
        'site_id',
        'language_id',
        'url',
        'dismissed_by',
    ];

    /** @return BelongsTo<Site, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** @return BelongsTo<Language, $this> */
    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }
}
