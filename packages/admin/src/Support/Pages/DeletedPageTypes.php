<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** The page types that were deleted after the pages of one restore, and what the person is told about them. */
final readonly class DeletedPageTypes
{
    /** @param  Collection<int, Blueprint>  $types */
    private function __construct(private Collection $types, private bool $mayBeNamed) {}

    /** @param  list<int>  $pageIds  every page that comes back with this one */
    public static function of(Page $page, array $pageIds): self
    {
        $pages = SiteAccess::current()->query($page::class)->onlyTrashed()->whereKey($pageIds);
        $typeIds = (clone $pages)->distinct()->pluck('blueprint_id');
        $types = Blueprint::query()->onlyTrashed()->whereKey($typeIds->all())->orderBy('id')->get()->toBase();

        if ($types->isEmpty()) {
            return new self($types, true);
        }

        // A type's name is only for somebody who may see a page of it.
        $seenTypeIds = $pages->whereIn('blueprint_id', $types->map(static fn (Blueprint $type): mixed => $type->getKey())->all())
            ->with(['blueprint' => static fn (Relation $type): Relation => $type->withTrashed()->with('roleRestrictions'), 'site'])->get()
            ->filter(static fn (Page $member): bool => Gate::allows('view', $member))->pluck('blueprint_id')->unique();

        return new self($types, $seenTypeIds->count() === $types->count());
    }

    /** @return Collection<int, mixed> */
    public function ids(): Collection
    {
        return $this->types->map(static fn (Blueprint $type): mixed => $type->getKey());
    }

    public function mayComeBack(): bool
    {
        return $this->types->every(static fn (Blueprint $type): bool => Gate::allows('restore', $type));
    }

    /** Before the restore: the type comes back too, or who can bring it back. */
    public function beforeRestore(): ?string
    {
        if ($this->types->isEmpty()) {
            return null;
        }

        if (! $this->mayBeNamed) {
            return (string) __('capell-admin::message.page_restore_type_unnamed');
        }

        return $this->mayComeBack()
            ? trans_choice('capell-admin::message.page_restore_type_too', $this->types->count(), ['types' => $this->names()])
            : $this->refusal();
    }

    /** Who can bring the type back; null leaves the general refusal, which names nothing. */
    public function refusal(): ?string
    {
        return $this->mayBeNamed
            ? trans_choice('capell-admin::message.page_restore_type_denied', $this->types->count(), ['types' => $this->names()])
            : null;
    }

    public function cameBack(): ?string
    {
        return $this->types->isEmpty() || ! $this->mayBeNamed
            ? null
            : trans_choice('capell-admin::message.page_restore_type_back', $this->types->count(), ['types' => $this->names()]);
    }

    private function names(): string
    {
        return $this->types->pluck('name')->implode(', ');
    }
}
