<?php

declare(strict_types=1);

namespace Capell\Core\Support\Url;

use Capell\Core\Enums\Database\DatabaseFamily;
use Capell\Core\Facades\CapellDatabase;
use Capell\Core\Models\PageUrl;
use Capell\Core\Support\Database\QueryDialects\TransactionLockStatements;

/**
 * Lets one change at a time ask whether an address is free, until that change is committed or rolled back.
 *
 * MySQL and MariaDB lock an address nobody has when it is read for update, and SQLite has one writer at a time.
 * PostgreSQL locks only rows that are there, so two changes could both find the same address free and take it.
 */
final class PageUrlClaim
{
    /** Call it right before the address is read, inside the transaction that saves it. */
    public static function hold(int|string|null $siteId, int|string|null $languageId, string $url): void
    {
        $pageUrl = new PageUrl;
        $connection = $pageUrl->getConnection();

        if ($connection->transactionLevel() === 0 || CapellDatabase::for($connection)->family() !== DatabaseFamily::PostgreSql) {
            return;
        }

        $connection->select(TransactionLockStatements::POSTGRES_ACQUIRE, [implode('|', [$pageUrl->getTable(), $siteId, $languageId, $url])], useReadPdo: false);
    }
}
