<?php

declare(strict_types=1);

namespace Capell\Core\Actions;

use Capell\Core\Exceptions\PageRestoreCancelledException;
use Capell\Core\Models\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * A page cannot be shown or edited without its page type. A type that was deleted after the page comes back
 * with it, or neither does. Call it inside the restore's transaction, before the pages are authorised: a type
 * that is back also brings back its role restrictions, which decide who may restore its pages.
 */
final class RestorePageTypesAction
{
    use AsFake;
    use AsObject;

    /**
     * @param  Collection<array-key, mixed>  $typeIds  the page type of every page that comes back
     * @return list<string> the names of the types that came back
     */
    public function handle(Collection $typeIds): array
    {
        $types = Blueprint::query()->onlyTrashed()->whereKey($typeIds->unique()->values()->all())->orderBy('id')->lockForUpdate()->get();

        foreach ($types as $type) {
            // Without a person, as in console maintenance, the restore of the pages decides.
            if (auth()->user() !== null && Gate::denies('restore', $type)) {
                throw PageRestoreCancelledException::typeNotRestorable();
            }

            // Another type may have become the default since; the old one does not take that back.
            if ($type->default && Blueprint::query()->where('type', $type->getRawOriginal('type'))->default()->exists()) {
                $type->default = false;
            }

            if (! $type->restore()) {
                throw PageRestoreCancelledException::typeNotRestorable();
            }
        }

        return array_values($types->map(static fn (Blueprint $type): string => $type->name)->all());
    }
}
