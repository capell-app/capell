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
 * This moves the role assignments an embedded install keeps in Capell's own table: editor
 * becomes author, publisher becomes editor, site_admin becomes administrator, and developer
 * becomes the switch plus administrator on every site, which is what it gave. A standalone
 * install keeps nothing here; the admin package moves its Spatie roles. down() reverses the
 * mapping, so a rollback followed by a migrate never moves anyone twice.
 */
return new class extends Migration
{
    private const string SWITCH_COLUMN = 'show_developer_tools';

    /** @var array<string, string> */
    private const array UP = [
        'editor' => 'author',
        'publisher' => 'editor',
        'site_admin' => 'administrator',
        'developer' => 'administrator',
    ];

    /** @var array<string, string> */
    private const array DOWN = [
        'author' => 'editor',
        'editor' => 'publisher',
        'administrator' => 'site_admin',
    ];

    public function up(): void
    {
        DB::transaction(fn () => $this->remap(self::UP, switchOnDevelopers: true));
    }

    public function down(): void
    {
        DB::transaction(fn () => $this->remap(self::DOWN, switchOnDevelopers: false));
    }

    /** @param  array<string, string>  $mapping */
    private function remap(array $mapping, bool $switchOnDevelopers): void
    {
        $table = TableName::resolve('capell_role_assignments');

        if (! Schema::hasTable($table)) {
            return;
        }

        $rows = DB::table($table)->get();

        if ($rows->isEmpty()) {
            return;
        }

        if ($switchOnDevelopers) {
            foreach ($rows->where('template', 'developer')->groupBy('assignable_type') as $type => $holders) {
                $this->switchOnDeveloperTools((string) $type, $holders->pluck('assignable_id')->all());
            }
        }

        // Work out the whole new set first, so a renamed value is never renamed twice.
        $final = [];

        foreach ($rows as $row) {
            $template = $mapping[$row->template] ?? $row->template;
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
};
