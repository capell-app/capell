<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Publishing;

use Capell\Admin\Support\Users\AccountQuestionMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Up to three people who can publish the record, such as "Ada, Ben or Cleo", so a reader knows whom to ask.
 *
 * @method static string|null run(Model $record)
 */
final class NamePagePublishersAction
{
    use AsFake;
    use AsObject;

    public function handle(Model $record): ?string
    {
        $siteId = $record->getAttribute('site_id');
        $typeId = $record->getAttribute('blueprint_id');

        // The site and the page type decide who may publish, so a list of files on many pages reads the people once.
        ['names' => $names] = AccountQuestionMemo::remember('publishers', [], [
            $record::class,
            is_numeric($siteId) ? (int) $siteId : null,
            is_numeric($typeId) ? (int) $typeId : null,
        ], fn (): array => ['names' => $this->names($record)]);

        return $names;
    }

    private function names(Model $record): ?string
    {
        $names = FindPagePublishersAction::run($record)
            ->map(static fn (User $person): mixed => $person->getAttribute('name'))
            ->filter(static fn (mixed $name): bool => is_string($name) && trim($name) !== '')
            ->unique()
            ->sort()
            ->take(3)
            ->values()
            ->all();

        return $names === [] ? null : Arr::join($names, ', ', (string) __('capell-admin::message.list_or'));
    }
}
