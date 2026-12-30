<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Enums\ContentStructure;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Models\Translation;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A page built from blocks stays one when its type starts to ask for HTML, because HTML holds only the text of its text
 * blocks. "Edit as HTML" on the page is the way to change it, and says what goes.
 *
 * @method static void run(Page $page)
 */
final class KeepPageBuiltFromBlocksAction
{
    use AsFake;
    use AsObject;

    /** Keeps every page of a type that has just stopped asking for blocks. */
    public static function forPagesOf(Blueprint $blueprint): void
    {
        Page::query()->withoutGlobalScopes()
            ->where('blueprint_id', $blueprint->getKey())
            ->whereNull('content_structure_override')
            ->select(['id'])
            ->chunkById(100, static function ($pages): void {
                $kept = self::holdingMoreThanText($pages->modelKeys());

                if ($kept !== []) {
                    Page::query()->withoutGlobalScopes()->whereKey($kept)->toBase()->update(['content_structure_override' => ContentStructure::Blocks->value]);
                }
            });
    }

    public static function holdsMoreThanText(Page $page): bool
    {
        return self::holdingMoreThanText([$page->getKey()]) !== [];
    }

    public function handle(Page $page): void
    {
        if (! $page->isDirty('blueprint_id') || filled($page->getAttributeFromArray('content_structure_override')) || $page->isDirty('content_structure_override')) {
            return;
        }

        $before = Blueprint::query()->whereKey($page->getOriginal('blueprint_id'))->first()?->content_structure;
        $after = Blueprint::query()->whereKey($page->blueprint_id)->first()?->content_structure;

        if ($before === ContentStructure::Blocks && $after !== ContentStructure::Blocks && self::holdsMoreThanText($page)) {
            $page->setAttribute('content_structure_override', ContentStructure::Blocks->value);
        }
    }

    /**
     * @param  array<array-key, mixed>  $pageIds
     * @return list<mixed>
     */
    private static function holdingMoreThanText(array $pageIds): array
    {
        return array_values(Translation::query()->withoutGlobalScopes()->toBase()
            ->where('translatable_type', new Page()->getMorphClass())
            ->whereIn('translatable_id', $pageIds)
            ->whereNull('deleted_at')
            ->where('content', 'like', '[%')
            ->get(['translatable_id', 'content'])
            ->filter(static function (object $words): bool {
                $blocks = is_string($words->content ?? null) ? json_decode($words->content, true) : null;

                return is_array($blocks) && array_any($blocks, static fn (mixed $block): bool => is_array($block) && isset($block['type']) && $block['type'] !== 'content');
            })
            ->pluck('translatable_id')
            ->unique()
            ->all());
    }
}
