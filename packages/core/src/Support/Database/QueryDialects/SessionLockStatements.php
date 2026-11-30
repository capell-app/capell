<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\QueryDialects;

/**
 * The statements a lock held by a database session runs, for each database family, kept with
 * the other dialect SQL. A named lock on MySQL and MariaDB and an advisory lock on PostgreSQL
 * belong to the session that took it, and are let go when that session ends.
 */
final class SessionLockStatements
{
    /** Keeps an idle MySQL or MariaDB session open for a day, so its lock outlives a long run. */
    public const string MYSQL_KEEP_IDLE_SESSION = 'SET SESSION wait_timeout = 86400';

    /** Takes the named lock, waiting up to the given seconds: 1 once taken. */
    public const string MYSQL_ACQUIRE = 'SELECT GET_LOCK(?, ?) AS acquired';

    /** The session's own id, to tell the holder apart from any later session. */
    public const string MYSQL_SESSION_ID = 'SELECT CONNECTION_ID() AS id';

    /** Lets go of the named lock: 1 when this session held it. */
    public const string MYSQL_RELEASE = 'SELECT RELEASE_LOCK(?) AS released';

    /** The id of the session holding the named lock, or null when none does. */
    public const string MYSQL_HOLDER = 'SELECT IS_USED_LOCK(?) AS holder';

    /** How long the session holding the named lock has been idle, in seconds. */
    public const string MYSQL_HOLDER_IDLE_SECONDS = 'SELECT p.TIME AS seconds FROM information_schema.PROCESSLIST p WHERE p.ID = IS_USED_LOCK(?)';

    /** Takes the advisory lock without waiting: true once taken. */
    public const string POSTGRES_TRY_ACQUIRE = 'SELECT pg_try_advisory_lock(?) AS acquired';

    /** Lets go of the advisory lock: true when this session held it. */
    public const string POSTGRES_RELEASE = 'SELECT pg_advisory_unlock(?) AS released';

    /** Whether this session still holds the advisory lock. */
    public const string POSTGRES_HELD = "SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype = 'advisory' AND classid = 0 AND objid = ? AND objsubid = 1 AND pid = pg_backend_pid() AND granted) AS held";

    /**
     * How long the session holding the advisory lock on this database has been open, in seconds.
     * The server lists the advisory locks of all its databases, and every install takes the same
     * key, so only this database's lock is read.
     */
    public const string POSTGRES_HOLDER_SECONDS = "SELECT CAST(EXTRACT(EPOCH FROM now() - a.backend_start) AS integer) AS seconds FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE l.locktype = 'advisory' AND l.database = (SELECT oid FROM pg_database WHERE datname = current_database()) AND l.classid = 0 AND l.objid = ? AND l.objsubid = 1 AND l.granted";

    /** The files an SQLite connection has open, by schema name, so a lock file can sit beside the main one. */
    public const string SQLITE_DATABASE_FILES = 'PRAGMA database_list';
}
