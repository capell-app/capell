<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A page type's "Allow editors to change layouts" switch becomes its page editing
 * mode. A page type that had the switch off keeps a form with no layout tools
 * (`simple`); one that had it on, or never set it, follows the default, which
 * shows the body and the layout as before. The old key is removed either way.
 *
 * down() restores the switch as off for `simple` page types and drops the mode.
 */
return new class extends Migration
{
    private const string OLD_KEY = 'layout_editable';

    private const string NEW_KEY = 'editing_mode';

    public function up(): void
    {
        $this->rewriteMeta(static function (array $meta): array {
            if (! array_key_exists(self::OLD_KEY, $meta)) {
                return $meta;
            }

            $wasEditable = $meta[self::OLD_KEY];
            unset($meta[self::OLD_KEY]);

            if (($wasEditable === false || $wasEditable === 0 || $wasEditable === '0') && ! isset($meta[self::NEW_KEY])) {
                $meta[self::NEW_KEY] = 'simple';
            }

            return $meta;
        });
    }

    public function down(): void
    {
        $this->rewriteMeta(static function (array $meta): array {
            if (! array_key_exists(self::NEW_KEY, $meta)) {
                return $meta;
            }

            if ($meta[self::NEW_KEY] === 'simple') {
                $meta[self::OLD_KEY] = false;
            }

            unset($meta[self::NEW_KEY]);

            return $meta;
        });
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $rewrite
     */
    private function rewriteMeta(callable $rewrite): void
    {
        if (! TableName::existsAndIsOwned('blueprints', '2026_05_10_190832_03_create_blueprints_table')) {
            return;
        }

        $table = TableName::resolve('blueprints');

        DB::table($table)
            ->whereNotNull('meta')
            ->orderBy('id')
            ->select(['id', 'meta'])
            ->chunkById(200, static function ($rows) use ($table, $rewrite): void {
                foreach ($rows as $row) {
                    $meta = is_string($row->meta) ? json_decode($row->meta, true) : null;

                    if (! is_array($meta)) {
                        continue;
                    }

                    $rewritten = $rewrite($meta);

                    if ($rewritten === $meta) {
                        continue;
                    }

                    DB::table($table)->where('id', $row->id)->update([
                        'meta' => $rewritten === [] ? null : json_encode($rewritten, JSON_THROW_ON_ERROR),
                    ]);
                }
            });
    }
};
