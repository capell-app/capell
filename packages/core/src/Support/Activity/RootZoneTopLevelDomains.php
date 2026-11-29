<?php

declare(strict_types=1);

namespace Capell\Core\Support\Activity;

use Throwable;
use UnexpectedValueException;

/**
 * The top-level domains delegated in the DNS root zone, from the list Core bundles (rebuilt by
 * `scripts/refresh-root-zone-tlds.php`). {@see ActivitySource} keeps a referrer only under one
 * of them.
 *
 * A list that is missing, fails to load or is not a list of names is reported once and treated
 * as empty: every referrer is then dropped, while the page view, its campaign and the visitor
 * marker are still recorded.
 */
final readonly class RootZoneTopLevelDomains
{
    public const string BUNDLED_PATH = __DIR__ . '/../../../resources/data/root-zone-tlds.php';

    public function __construct(private string $path = self::BUNDLED_PATH) {}

    /** Whether a lowercased top-level domain, such as `com` or `xn--p1ai`, is delegated. */
    public function isDelegated(string $tld): bool
    {
        return isset($this->load()[$tld]);
    }

    /**
     * Each list is read once per process, shared by every instance; a broken one is reported
     * once.
     *
     * @return array<string, int>
     */
    private function load(): array
    {
        /** @var array<string, array<string, int>> $loaded */
        static $loaded = [];

        $path = $this->path;

        if (array_key_exists($path, $loaded)) {
            return $loaded[$path];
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
            return $loaded[$path] = array_flip($tlds);
        } catch (Throwable $throwable) {
            report($throwable);

            return $loaded[$path] = [];
        }
    }
}
