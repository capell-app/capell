<?php

declare(strict_types=1);

namespace Capell\Core\Events;

/**
 * Something was saved and nobody can say any more which stored copies show it, so every one of them must be
 * made again. Listeners clear what they keep outside Core's own cache.
 */
final readonly class StoredCopiesOutdated {}
