<?php

declare(strict_types=1);

namespace Capell\Core\Enums;

use Capell\Core\Models\Blueprint;
use Illuminate\Database\Eloquent\Model;

/**
 * What a page's admin form offers: its body, its layout, or both. It is read
 * from the page's `meta.editing_mode`, then its page type's (blueprint's). The
 * admin never offers it as a choice: seeders and code set it. It changes the
 * admin form only, never what visitors see.
 */
enum PageEditingMode: string
{
    /** Title and body; no layout tools on the form. */
    case Simple = 'simple';

    /** Title and body, with the page's layout beside it. */
    case SimpleVisual = 'simple_visual';

    /** Title and layout; the page has no body field. */
    case LayoutFirst = 'layout_first';

    public const string META_KEY = 'editing_mode';

    public static function default(): self
    {
        return self::SimpleVisual;
    }

    public static function fromValue(mixed $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        return is_string($value) ? self::tryFrom($value) : null;
    }

    /**
     * The page's own choice, otherwise its page type's, otherwise the default.
     */
    public static function forPage(?Model $page): self
    {
        if (! $page instanceof Model) {
            return self::default();
        }

        $own = self::fromValue(data_get($page->getAttribute('meta'), self::META_KEY));

        if ($own instanceof self) {
            return $own;
        }

        $blueprint = $page->getRelationValue('blueprint');

        return self::forBlueprint($blueprint instanceof Blueprint ? $blueprint : null);
    }

    public static function forBlueprint(?Blueprint $blueprint): self
    {
        if (! $blueprint instanceof Blueprint) {
            return self::default();
        }

        return self::fromValue(data_get($blueprint->getAttribute('meta'), self::META_KEY)) ?? self::default();
    }

    public function showsBody(): bool
    {
        return $this !== self::LayoutFirst;
    }

    public function showsLayout(): bool
    {
        return $this !== self::Simple;
    }
}
