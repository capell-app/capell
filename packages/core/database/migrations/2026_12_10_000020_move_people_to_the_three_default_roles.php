<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every site now has three default roles: Author, Editor and Administrator, and developer
 * tools are a switch on the person's account rather than a role.
 *
 * Standalone roles: admin becomes administrator, editor stays editor, and each person who
 * held developer gets the switch and keeps every other role they held. Embedded role
 * assignments: editor becomes author, publisher becomes editor, site_admin becomes
 * administrator, and developer becomes the switch plus administrator on every site,
 * which is what it gave. Custom roles are left alone.
 */
return new class extends Migration
{
    private const string SWITCH_COLUMN = 'show_developer_tools';

    /** @var array<string, string> */
    private const array EMBEDDED_TEMPLATES = [
        'editor' => 'author',
        'publisher' => 'editor',
        'site_admin' => 'administrator',
        'developer' => 'administrator',
    ];

    public function up(): void
    {
        DB::transaction(function (): void {
            $this->moveStandaloneRoles();
            $this->moveEmbeddedAssignments();
        });
    }

    public function down(): void
    {
        // The switch and the renamed roles carry everything the old roles gave, so there is nothing to put back.
    }

    private function moveStandaloneRoles(): void
    {
        $roles = (string) config('permission.table_names.roles', 'roles');
        $modelHasRoles = (string) config('permission.table_names.model_has_roles', 'model_has_roles');

        if (! Schema::hasTable($roles) || ! Schema::hasTable($modelHasRoles)) {
            return;
        }

        $roleKey = (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';

        foreach (DB::table($roles)->where('name', 'developer')->get() as $developer) {
            $holders = DB::table($modelHasRoles)->where($roleKey, $developer->id)->get(['model_type', 'model_id']);

            foreach ($holders->groupBy('model_type') as $modelType => $rows) {
                $this->switchOnDeveloperTools((string) $modelType, $rows->pluck('model_id')->all());
            }

            DB::table($modelHasRoles)->where($roleKey, $developer->id)->delete();
            $this->deleteRole($roles, (int) $developer->id);
        }

        foreach (DB::table($roles)->where('name', 'admin')->get() as $admin) {
            $administrator = DB::table($roles)
                ->where('name', 'administrator')
                ->where('guard_name', $admin->guard_name)
                ->when($this->teamColumn($roles) !== null, function ($query) use ($admin, $roles) {
                    $column = (string) $this->teamColumn($roles);

                    return $admin->{$column} === null ? $query->whereNull($column) : $query->where($column, $admin->{$column});
                })
                ->first();

            if ($administrator === null) {
                DB::table($roles)->where('id', $admin->id)->update(['name' => 'administrator']);

                continue;
            }

            // Both exist: move everyone holding admin onto administrator, then drop admin.
            // Copy only the key columns: an install may add a generated column to this table.
            $team = $this->teamColumn($modelHasRoles);

            foreach (DB::table($modelHasRoles)->where($roleKey, $admin->id)->get() as $assignment) {
                $row = [$roleKey => $administrator->id, 'model_type' => $assignment->model_type, 'model_id' => $assignment->model_id];

                if ($team !== null) {
                    $row[$team] = $assignment->{$team};
                }

                DB::table($modelHasRoles)->insertOrIgnore($row);
            }

            DB::table($modelHasRoles)->where($roleKey, $admin->id)->delete();
            $this->deleteRole($roles, (int) $admin->id);
        }
    }

    private function moveEmbeddedAssignments(): void
    {
        $table = TableName::resolve('capell_role_assignments');

        if (! Schema::hasTable($table)) {
            return;
        }

        $rows = DB::table($table)->get();

        if ($rows->isEmpty()) {
            return;
        }

        $developers = $rows->where('template', 'developer');

        foreach ($developers->groupBy('assignable_type') as $type => $holders) {
            $this->switchOnDeveloperTools((string) $type, $holders->pluck('assignable_id')->all());
        }

        // Work out the whole new set first, so a renamed value is never renamed twice.
        $final = [];

        foreach ($rows as $row) {
            $template = self::EMBEDDED_TEMPLATES[$row->template] ?? $row->template;
            $key = implode('|', [$row->assignable_type, $row->assignable_id, $template, $row->site_id ?? '']);

            $final[$key] ??= [
                'assignable_type' => $row->assignable_type,
                'assignable_id' => $row->assignable_id,
                'template' => $template,
                'site_id' => $row->site_id,
                'created_at' => $row->created_at,
                'updated_at' => now(),
            ];
        }

        DB::table($table)->delete();

        foreach (array_chunk(array_values($final), 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    /** @param  array<mixed>  $ids */
    private function switchOnDeveloperTools(string $modelType, array $ids): void
    {
        $class = Relation::getMorphedModel($modelType) ?? $modelType;

        if ($ids === [] || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return;
        }

        $model = new $class;
        $table = $model->getTable();

        if (! Schema::hasColumn($table, self::SWITCH_COLUMN)) {
            return;
        }

        DB::connection($model->getConnectionName())
            ->table($table)
            ->whereIn($model->getKeyName(), $ids)
            ->update([self::SWITCH_COLUMN => true]);
    }

    private function deleteRole(string $roles, int $id): void
    {
        $roleHasPermissions = (string) config('permission.table_names.role_has_permissions', 'role_has_permissions');
        $roleKey = (string) config('permission.column_names.role_pivot_key', 'role_id') ?: 'role_id';

        if (Schema::hasTable($roleHasPermissions)) {
            DB::table($roleHasPermissions)->where($roleKey, $id)->delete();
        }

        DB::table($roles)->where('id', $id)->delete();
    }

    private function teamColumn(string $table): ?string
    {
        $column = (string) config('permission.column_names.team_foreign_key', 'team_id');

        return $column !== '' && Schema::hasColumn($table, $column) ? $column : null;
    }
};
