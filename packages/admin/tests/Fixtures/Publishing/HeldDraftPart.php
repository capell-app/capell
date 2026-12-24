<?php

declare(strict_types=1);

namespace Capell\Admin\Tests\Fixtures\Publishing;

use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Models\Page;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Override;

/** A package's part of a draft that writes one column of the page, and fails when a test asks for that. */
final class HeldDraftPart implements PageDraftPart
{
    /**
     * @param  (Closure(): void)|null  $before
     * @param  list<string>  $otherPages
     */
    public function __construct(private readonly string $column, public ?Closure $before = null, public array $otherPages = []) {}

    #[Override]
    public function key(): string
    {
        return $this->column;
    }

    #[Override]
    public function name(): string
    {
        return 'The ' . $this->column;
    }

    #[Override]
    public function changedSince(Model $record, array $part): array
    {
        $live = $record->getAttribute($this->column);

        return $live === $part['from'] ? [] : [(string) json_encode($live) => $this->name()];
    }

    #[Override]
    public function otherPages(Model $record, array $part): array
    {
        return $this->otherPages;
    }

    #[Override]
    public function publish(Model $record, array $part, Authenticatable $actor): void
    {
        ($this->before ?? static fn (): null => null)();

        Page::query()->whereKey($record->getKey())->firstOrFail()->update([$this->column => $part['to']]);
    }
}
