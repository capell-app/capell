<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An install has one default language, but two imports running at once could each find none and both create
 * theirs as the default. default_marker holds 1 on the live default and NULL on every other row, and its unique
 * index lets the database refuse a second default, since NULLs never clash on any supported database.
 *
 * An install that already has more than one live default keeps the one Capell reads as the default (the lowest
 * id) and the others stop being defaults. down() removes the constraint but does not bring those back.
 */
return new class extends Migration
{
    private const string UNIQUE_INDEX = 'languages_one_default_unique';

    public function up(): void
    {
        if (! TableName::existsAndIsOwned('languages', '2026_05_10_190832_02_create_languages_table')) {
            return;
        }

        $table = TableName::resolve('languages');

        if (! Schema::hasColumn($table, 'default_marker')) {
            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->unsignedTinyInteger('default_marker')->nullable();
            });
        }

        DB::transaction(static function () use ($table): void {
            $kept = DB::table($table)->whereNull('deleted_at')->where('default', true)->orderBy('id')->value('id');

            DB::table($table)->update(['default_marker' => null]);

            if ($kept === null) {
                return;
            }

            DB::table($table)->whereNull('deleted_at')->where('default', true)->where('id', '!=', $kept)->update(['default' => false]);
            DB::table($table)->where('id', $kept)->update(['default_marker' => 1]);
        });

        if (! Schema::hasIndex($table, TableName::namedIndex('languages', self::UNIQUE_INDEX))) {
            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->unique('default_marker', TableName::namedIndex('languages', self::UNIQUE_INDEX));
            });
        }
    }

    public function down(): void
    {
        if (! TableName::existsAndIsOwned('languages', '2026_05_10_190832_02_create_languages_table')) {
            return;
        }

        $table = TableName::resolve('languages');

        if (Schema::hasIndex($table, TableName::namedIndex('languages', self::UNIQUE_INDEX))) {
            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropUnique(TableName::namedIndex('languages', self::UNIQUE_INDEX));
            });
        }

        if (Schema::hasColumn($table, 'default_marker')) {
            Schema::table($table, static function (Blueprint $blueprint): void {
                $blueprint->dropColumn('default_marker');
            });
        }
    }
};
