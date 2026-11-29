<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Illuminate\Support\Facades\Cache;
use Throwable;
use UnexpectedValueException;

/**
 * The top-level domains delegated in the DNS root zone, from the list Core bundles (rebuilt by
 * `scripts/refresh-root-zone-tlds.php`). {@see ActivitySource} keeps a referrer only under one
 * of them.
 *
 * A list that is missing, fails to load or is not a list of names is treated as empty: every
 * referrer is then dropped, while the page view, its campaign and the visitor marker are still
 * recorded. It is reported at most once an hour per cache store, so once an hour in all with a
 * shared store such as Redis, once an hour per server with a `file` store, and on every
 * request with the `array` store or while the cache is down. Without that, PHP-FPM, which
 * starts every request with empty statics, would report it on nearly every referred page
 * view. A long-lived process (Octane, a queue worker) tries a broken list again after the same
 * interval, so a repaired list is picked up without a restart.
 */
final class RootZoneTopLevelDomains
{
    public const string BUNDLED_PATH = __DIR__ . '/../../../resources/data/root-zone-tlds.php';

    /** Seconds between reports of the same broken list, and between attempts to read it again. */
    public const int RETRY_SECONDS = 3600;

    /**
     * Lists read in this process, by path, shared by every instance.
     *
     * @var array<string, array<string, int>>
     */
    private static array $loaded = [];

    /**
     * When this process may next try a broken list, as a Unix time, by path.
     *
     * @var array<string, int>
     */
    private static array $brokenUntil = [];

    public function __construct(private readonly string $path = self::BUNDLED_PATH) {}

    /** Whether a lowercased top-level domain, such as `com` or `xn--p1ai`, is delegated. */
    public function isDelegated(string $tld): bool
    {
        return isset($this->load()[$tld]);
    }

    /** @return array<string, int> */
    private function load(): array
    {
        $path = $this->path;

        if (array_key_exists($path, self::$loaded)) {
            return self::$loaded[$path];
        }

        if (isset(self::$brokenUntil[$path]) && self::$brokenUntil[$path] > now()->getTimestamp()) {
            return [];
        }

        try {
            throw_unless(is_file($path), UnexpectedValueException::class, 'The root zone TLD list is missing: ' . $path);
            $tlds = require $path;
            throw_unless(
                is_array($tlds) && $tlds !== [] && array_is_list($tlds) && array_all($tlds, fn (mixed $tld): bool => is_string($tld)),
                UnexpectedValueException::class,
                'The root zone TLD list is not a list of names: ' . $path,
            );

            /** @var list<string> $tlds */
            return self::$loaded[$path] = array_flip($tlds);
        } catch (Throwable $throwable) {
            self::$brokenUntil[$path] = now()->getTimestamp() + self::RETRY_SECONDS;
            $this->reportUnlessRecentlyReported($throwable);

            return [];
        }
    }

    private function reportUnlessRecentlyReported(Throwable $throwable): void
    {
        try {
            $first = Cache::add('capell:root-zone-tlds:reported:' . hash('xxh128', $this->path), true, self::RETRY_SECONDS);
        } catch (Throwable) {
            // Without a working cache, reporting on every request beats never reporting.
            $first = true;
        }

        report_if($first, $throwable);
    }
}
