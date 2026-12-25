<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The installer used to write the business name itself into the footer line, so a later change of
 * name never reached visitors. This puts the stand-in `:name` in its place, and only in a line that
 * is exactly the one the installer wrote for a name the site has or had. Every other line, and every
 * other meta key, stays as it is. Running it again changes nothing.
 *
 * `:name` prints the business name, else the title of the site in that language, else the internal
 * name. Where one of those differs from the name that was in the line, visitors read the new one from
 * then on. down() leaves the lines as they are: the name that was in them is not kept.
 */
return new class extends Migration
{
    /** @var list<string>|null asked once, however many sites there are */
    private ?array $historyColumns = null;

    public function up(): void
    {
        if (! TableName::existsAndIsOwned('sites', '2026_05_10_190832_05_create_sites_table')
            || ! TableName::existsAndIsOwned('translations', '2026_05_10_190832_07_create_translations_table')) {
            return;
        }

        $translations = TableName::resolve('translations');

        DB::table(TableName::resolve('sites'))->select(['id', 'name'])->chunkById(200, function (iterable $sites) use ($translations): void {
            foreach ($sites as $site) {
                $rows = DB::table($translations)
                    ->whereIn('translatable_type', ['site', 'Capell\\Core\\Models\\Site'])
                    ->where('translatable_id', $site->id)
                    ->whereNotNull('meta')
                    ->get(['id', 'title', 'meta']);
                $names = null;

                foreach ($rows as $row) {
                    $meta = is_string($row->meta) ? json_decode($row->meta, true) : null;
                    $line = is_array($meta) ? ($meta['footer_copy'] ?? null) : null;

                    if (! is_string($line) || preg_match('/^<p>&copy; :year (.+)<\/p>$/su', $line, $written) !== 1) {
                        continue;
                    }

                    // "Capell" is the name the installer falls back to when nobody gave one.
                    $names ??= ['Capell', $site->name, ...$rows->pluck('title')->all(), ...$this->earlierNames($site->id)];

                    if (! in_array($written[1], $names, true)) {
                        continue;
                    }

                    $meta['footer_copy'] = '© :year :name';
                    DB::table($translations)->where('id', $row->id)->update(['meta' => json_encode($meta)]);
                }
            }
        });
    }

    public function down(): void
    {
        //
    }

    /** @return list<string> the names the activity log says the site had before */
    private function earlierNames(int|string $siteId): array
    {
        $model = Config::get('activitylog.activity_model');
        $activity = is_string($model) && is_subclass_of($model, Model::class) ? new $model : null;
        $connection = $activity instanceof Model ? $activity->getConnectionName() : Config::get('activitylog.database_connection');
        $table = $activity instanceof Model ? $activity->getTable() : Config::get('activitylog.table_name', 'activity_log');
        $connection = is_string($connection) ? $connection : null;

        if (! is_string($table)) {
            return [];
        }

        $columns = $this->historyColumns ??= $this->historyColumns($connection, $table);

        if ($columns === []) {
            return [];
        }

        $names = [];
        $entries = DB::connection($connection)->table($table)
            ->whereIn('subject_type', ['site', 'Capell\\Core\\Models\\Site'])
            ->where('subject_id', $siteId)
            ->where('event', 'updated')
            ->orderBy('id')
            ->select($columns)
            ->cursor();

        foreach ($entries as $entry) {
            foreach ($columns as $column) {
                $changes = is_string($entry->{$column}) ? json_decode($entry->{$column}, true) : null;
                $name = is_array($changes) ? data_get($changes, 'old.name') : null;

                if (is_string($name)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /** @return list<string> version 5 of the activity log keeps the old values in attribute_changes, version 4 in properties */
    private function historyColumns(?string $connection, string $table): array
    {
        if (! Schema::connection($connection)->hasTable($table)) {
            return [];
        }

        return array_values(array_filter(
            ['attribute_changes', 'properties'],
            static fn (string $column): bool => Schema::connection($connection)->hasColumn($table, $column),
        ));
    }
};
