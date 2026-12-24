<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\QueryDialects;

/**
 * The statements that read and set how long a session waits for a row somebody else holds, for each
 * database family, kept with the other dialect SQL. MySQL and MariaDB count in seconds, PostgreSQL
 * and SQLite in milliseconds. The new wait is a whole number put in place of %d.
 */
final class LockWaitStatements
{
    public const string MYSQL_READ = 'SELECT @@SESSION.innodb_lock_wait_timeout';

    public const string MYSQL_SET = 'SET SESSION innodb_lock_wait_timeout = %d';

    /** PostgreSQL waits for ever at 0. */
    public const string POSTGRES_READ = "SELECT setting FROM pg_settings WHERE name = 'lock_timeout'";

    public const string POSTGRES_SET = 'SET lock_timeout = %d';

    /** SQLite does not wait at all at 0. */
    public const string SQLITE_READ = 'PRAGMA busy_timeout';

    public const string SQLITE_SET = 'PRAGMA busy_timeout = %d';
}
