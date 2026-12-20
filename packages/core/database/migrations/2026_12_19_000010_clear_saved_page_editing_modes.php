<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The page form used to offer a choice of what it shows, saved in `meta.editing_mode` on a page
 * or its page type. There is one editor now, so a saved "Title and content" or "Title and layout"
 * would keep that page stuck in a reduced form. This removes the key and keeps every other meta
 * key as it was.
 *
 * The error and maintenance page types keep theirs: Capell seeds them with title and content
 * only, and seeding them again would put it back. The migration reads raw rows, so it does not
 * depend on models or enums that may change, and running it again changes nothing. down() has
 * nothing to restore: the old choice no longer exists.
 */
return new class extends Migration
{
    private const string KEY = 'editing_mode';

    /** Page types whose mode Capell seeds; see BlueprintCreator. */
    private const array SEEDED_PAGE_TYPE_KEYS = ['error', 'maintenance'];

    public function up(): void
    {
        if (TableName::existsAndIsOwned('pages', '2026_05_10_190832_12_create_pages_table')) {
            $this->clear(DB::table(TableName::resolve('pages')));
        }

        if (TableName::existsAndIsOwned('blueprints', '2026_05_10_190832_03_create_blueprints_table')) {
            $this->clear(
                DB::table(TableName::resolve('blueprints'))
                    ->where(static fn (Builder $query): Builder => $query
                        ->where('type', '!=', 'page')
                        ->orWhereNotIn('key', self::SEEDED_PAGE_TYPE_KEYS)),
            );
        }
    }

    public function down(): void
    {
        //
    }

    private function clear(Builder $query): void
    {
        $table = $query->from;

        $query->whereNotNull('meta')->select(['id', 'meta'])->chunkById(500, static function (iterable $rows) use ($table): void {
            foreach ($rows as $row) {
                $meta = is_string($row->meta) ? json_decode($row->meta, true) : null;

                if (! is_array($meta) || ! array_key_exists(self::KEY, $meta)) {
                    continue;
                }

                unset($meta[self::KEY]);

                DB::table($table)->where('id', $row->id)->update(['meta' => $meta === [] ? null : json_encode($meta)]);
            }
        });
    }
};
