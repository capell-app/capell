<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Pages;

use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\SiteAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/** The page types that were deleted after the pages of one restore, and what the person is told about them. */
final readonly class DeletedPageTypes
{
    /** @param  Collection<int, Blueprint>  $types */
    private function __construct(private Collection $types) {}

    /** @param  list<int>  $pageIds  every page that comes back with this one */
    public static function of(Page $page, array $pageIds): self
    {
        $typeIds = SiteAccess::current()->query($page::class)->onlyTrashed()->whereKey($pageIds)->distinct()->pluck('blueprint_id');

        return new self(Blueprint::query()->onlyTrashed()->whereKey($typeIds->all())->orderBy('id')->get()->toBase());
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

        return $this->mayComeBack()
            ? trans_choice('capell-admin::message.page_restore_type_too', $this->types->count(), ['types' => $this->names()])
            : trans_choice('capell-admin::message.page_restore_type_denied', $this->types->count(), ['types' => $this->names()]);
    }

    public function cameBack(): ?string
    {
        return $this->types->isEmpty()
            ? null
            : trans_choice('capell-admin::message.page_restore_type_back', $this->types->count(), ['types' => $this->names()]);
    }

    private function names(): string
    {
        return $this->types->pluck('name')->implode(', ');
    }
}
