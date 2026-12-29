<?php

declare(strict_types=1);

namespace Capell\Core\Enums\Diagnostics;

/** What most likely makes a page slow, from what was measured. */
enum SlowPageCause: string
{
    /** The same question is put to the database again and again. */
    case RepeatedQuery = 'repeated_query';

    /** The database takes at least half of the time. */
    case Database = 'database';

    /** Many different questions, each of them quick. */
    case ManyQueries = 'many_queries';

    /** Every visit builds the page again, because no copy of it may be kept. */
    case NotStored = 'not_stored';

    /** Putting the page together takes the time. */
    case Building = 'building';
}
