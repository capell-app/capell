<?php

declare(strict_types=1);

use Capell\Core\Models\Site;
use Capell\Core\Models\Translation;
use Capell\Frontend\Contracts\Cache\TranslationCacheDependencyResolver;
use Capell\Frontend\Support\Cache\TranslationCacheDependencyRegistry;

it('collects each root once from the resolvers that support a translation', function (): void {
    $site = (new Site)->forceFill(['id' => 7]);
    $otherSite = (new Site)->forceFill(['id' => 8]);
    $resolver = static fn (bool $supports, Site ...$roots): TranslationCacheDependencyResolver => new readonly class($supports, $roots) implements TranslationCacheDependencyResolver
    {
        /** @param array<array-key, Site> $roots */
        public function __construct(private bool $supports, private array $roots) {}

        public function supports(Translation $translation): bool
        {
            return $this->supports;
        }

        public function roots(Translation $translation): iterable
        {
            yield from array_values($this->roots);
        }
    };

    $registry = new TranslationCacheDependencyRegistry([
        $resolver(true, $site),
        $resolver(false, $otherSite),
        $resolver(true, $site),
    ]);

    expect(array_map(static fn (Site $root): int => $root->id, $registry->roots(new Translation)))->toBe([7])
        ->and(new TranslationCacheDependencyRegistry([])->roots(new Translation))->toBe([]);
});
