<?php

declare(strict_types=1);

namespace Capell\Core\Tests\Support\Install;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** An application's own database, with nothing in it but a users table with the key the test asks for. */
final class HostUsersTable
{
    private const string CONNECTION = 'host_users_table';

    /**
     * @template TResult
     *
     * @param  Closure(Blueprint): mixed  $key
     * @param  Closure(): TResult  $test
     * @return TResult
     */
    public static function keyedBy(Closure $key, Closure $test): mixed
    {
        $default = config('database.default');
        config([
            'database.connections.' . self::CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'database.default' => self::CONNECTION,
        ]);

        try {
            Schema::create('users', static function (Blueprint $table) use ($key): void {
                $key($table);
                $table->string('email');
            });

            return $test();
        } finally {
            config(['database.default' => $default]);
            DB::purge(self::CONNECTION);
        }
    }
}
