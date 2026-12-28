<?php

declare(strict_types=1);

namespace Capell\Core\Support\Database\QueryDialects;

/**
 * The statements a lock held until the end of a transaction runs, kept with the other dialect SQL. The database
 * lets go of it on commit and on rollback, so there is nothing to release.
 */
final class TransactionLockStatements
{
    /** Takes the lock that belongs to a text, waiting for the transaction that has it. */
    public const string POSTGRES_ACQUIRE = 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))';
}
