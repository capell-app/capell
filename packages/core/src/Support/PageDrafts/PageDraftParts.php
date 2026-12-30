<?php

declare(strict_types=1);

namespace Capell\Core\Support\PageDrafts;

use Capell\Core\Contracts\PageDrafts\PageDraftPart;
use Capell\Core\Models\PageDraft;
use Closure;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The packages that put the parts of a draft live, and the draft that is going live now. */
final class PageDraftParts
{
    private ?PageDraft $publishing = null;

    /** @var list<string> */
    private array $openParts = [];

    /** @return array<string, PageDraftPart> */
    public function all(): array
    {
        $parts = [];

        foreach (app()->tagged(PageDraftPart::TAG) as $part) {
            throw_unless($part instanceof PageDraftPart, LogicException::class, sprintf('%s must implement %s.', get_debug_type($part), PageDraftPart::class));
            throw_if(isset($parts[$part->key()]), LogicException::class, sprintf('Two packages use the draft part "%s".', $part->key()));

            $parts[$part->key()] = $part;
        }

        return $parts;
    }

    /** @return list<string> the other pages that visitors see change when this draft goes live */
    public function otherPages(Model $record, PageDraft $draft): array
    {
        $pages = [];

        foreach (array_intersect_key($this->all(), $draft->parts ?? []) as $key => $part) {
            $pages = [...$pages, ...$part->otherPages($record, $draft->part($key) ?? [])];
        }

        return array_values(array_unique($pages));
    }

    /** The draft whose parts are being written now, so that a page version can hold what the draft changes. */
    public function publishing(): ?PageDraft
    {
        return $this->publishing;
    }

    /** Whether the open editor of this part is writing it now: that has what somebody typed last, and the stored draft may not. */
    public function isWrittenByItsEditor(string $key): bool
    {
        return in_array($key, $this->openParts, true);
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @param  list<string>  $openParts  the parts that their own open editor writes
     * @return TResult
     */
    public function whilePublishing(PageDraft $draft, Closure $callback, array $openParts = []): mixed
    {
        $previous = [$this->publishing, $this->openParts];
        [$this->publishing, $this->openParts] = [$draft, $openParts];

        try {
            return $callback();
        } finally {
            [$this->publishing, $this->openParts] = $previous;
        }
    }
}
