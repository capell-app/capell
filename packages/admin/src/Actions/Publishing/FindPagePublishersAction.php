<?php

declare(strict_types=1);

namespace Capell\Admin\Actions\Publishing;

use Capell\Core\Enums\Install\InstallMode;
use Capell\Core\Models\RoleAssignment;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Capell\Core\Support\Publishing\PublishAbility;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Spatie\Permission\PermissionRegistrar;

/**
 * Everybody who may publish a page, or another record that can be sent for review, on its own site. Only people given a role or a permission there, or on
 * every site, are asked about, so an application with many customers does not check each of them.
 *
 * @method static Collection<int, User> run(Model $page)
 */
final class FindPagePublishersAction
{
    use AsFake;
    use AsObject;

    /** @return Collection<int, User> */
    public function handle(Model $page): Collection
    {
        $model = config('auth.providers.users.model');

        if (! is_string($model) || ! is_a($model, User::class, true)) {
            return new Collection;
        }

        $siteId = (int) $page->getAttribute('site_id');

        $people = $model::query()->findMany($this->candidateIds((new $model)->getMorphClass(), $siteId));

        return $people
            ->filter(static fn (User $person): bool => PermissionTeamContext::run(
                $siteId,
                static fn (): bool => PublishAbility::allows($person, $page),
                $person,
            ))
            ->values();
    }

    /** @return list<int|string> */
    private function candidateIds(string $morphClass, int $siteId): array
    {
        if (InstallMode::isEmbedded()) {
            $assignments = RoleAssignment::query()->where('assignable_type', $morphClass);

            return array_values($assignments
                ->where(fn ($query) => $query->whereNull('site_id')->orWhere('site_id', $siteId))
                ->pluck('assignable_id')
                ->unique()
                ->all());
        }

        return array_values(array_unique([
            ...$this->holders('model_has_roles', $morphClass, $siteId),
            ...$this->holders('model_has_permissions', $morphClass, $siteId),
        ]));
    }

    /** @return list<int|string> */
    private function holders(string $table, string $morphClass, int $siteId): array
    {
        $teamColumn = config()->string('permission.column_names.team_foreign_key', 'team_id');
        $modelKey = config()->string('permission.column_names.model_morph_key', 'model_id');

        $holders = DB::table(config()->string('permission.table_names.' . $table, $table))->where('model_type', $morphClass);

        return array_values($holders
            ->when(resolve(PermissionRegistrar::class)->teams, fn (Builder $query): Builder => $query
                ->where(fn (Builder $team): Builder => $team->whereNull($teamColumn)->orWhere($teamColumn, $siteId)))
            ->distinct()
            ->pluck($modelKey)
            ->all());
    }
}
