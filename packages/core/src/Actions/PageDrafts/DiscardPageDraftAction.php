<?php

declare(strict_types=1);

namespace Capell\Core\Actions\PageDrafts;

use Capell\Core\Exceptions\PageDraftSavedMeanwhileException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** Throws the draft of a page away, with the pictures only it has. The live page stays as it is. */
final class DiscardPageDraftAction
{
    use AsFake;
    use AsObject;

    /** @throws PageDraftSavedMeanwhileException when it is not the draft this person saw */
    public function handle(Model $record, Authenticatable $actor, string $openedRevision): void
    {
        DB::transaction(static function () use ($record, $actor, $openedRevision): void {
            [, $draft] = LockPageDraftAction::run($record, $actor, $openedRevision);
            $draft?->delete();
        });
    }
}
