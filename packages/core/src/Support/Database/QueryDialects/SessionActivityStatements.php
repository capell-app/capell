<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\QueryDialects;

/**
 * The statements that tell whether a database session still works on something, for each database
 * family, kept with the other dialect SQL. A server finishes the statement it was sent, also when
 * the program that sent it is gone. SQLite has no server, so there its work ends with the program.
 * A connection pool can give the session of a killed program to the one that asks, which then does
 * not count: it is at work on the question itself.
 */
final class SessionActivityStatements
{
    public const string MYSQL_SESSION_ID = SessionLockStatements::MYSQL_SESSION_ID;

    public const string MYSQL_WORKING = "SELECT COUNT(*) AS working FROM information_schema.PROCESSLIST WHERE ID = ? AND ID <> CONNECTION_ID() AND COMMAND <> 'Sleep'";

    public const string POSTGRES_SESSION_ID = 'SELECT pg_backend_pid() AS id';

    public const string POSTGRES_WORKING = "SELECT COUNT(*) AS working FROM pg_stat_activity WHERE pid = ? AND pid <> pg_backend_pid() AND datname = current_database() AND state = 'active'";
}
